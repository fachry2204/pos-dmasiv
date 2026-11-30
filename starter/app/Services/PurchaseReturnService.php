<?php

namespace App\Services;

use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Location;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Returns received goods to the supplier. Stock leaves the location, the
 * invoice's outstanding debt is reduced by the net cost of the returned units
 * (invoice discount included), and the moving average cost is left unchanged.
 */
final class PurchaseReturnService
{
    /** @param array<int, array{purchase_item_id:int, quantity:int}> $lines */
    public function return(Purchase $purchase, array $lines, string $reason, int $actorId): array
    {
        return DB::transaction(function () use ($purchase, $lines, $reason, $actorId): array {
            $locked = Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'received') {
                throw ValidationException::withMessages(['status' => 'Retur hanya dapat dibuat untuk barang masuk yang sudah diterima.']);
            }
            $location = Location::query()->whereKey($locked->location_id)->firstOrFail();
            if (! $location->is_active) {
                throw ValidationException::withMessages(['location_id' => 'Lokasi penyimpanan sudah tidak aktif.']);
            }

            $items = $locked->items()->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $subtotalCents = (int) round((float) $locked->subtotal * 100);
            $discountCents = (int) round((float) $locked->discount_amount * 100);

            $requested = [];
            foreach ($lines as $line) {
                $item = $items->get($line['purchase_item_id']);
                if (! $item) {
                    throw ValidationException::withMessages(['items' => 'Item tidak termasuk dalam pembelian ini.']);
                }
                $left = (int) $item->quantity - (int) $item->returned_quantity;
                if ($line['quantity'] < 1 || $line['quantity'] > $left) {
                    throw ValidationException::withMessages(['items' => 'Jumlah retur melebihi sisa yang bisa dikembalikan ('.$left.') untuk produk ID '.$item->product_id.'.']);
                }
                $requested[$item->id] = ($requested[$item->id] ?? 0) + $line['quantity'];
            }

            $returnCents = 0; $perItem = [];
            foreach ($requested as $itemId => $qty) {
                $item = $items->get($itemId);
                $lineCents = (int) round((float) $item->line_total * 100);
                $discountShare = $subtotalCents > 0 ? intdiv($lineCents * $discountCents, $subtotalCents) : 0;
                $netLineCents = $lineCents - $discountShare;
                $amountCents = (int) round($netLineCents * $qty / (int) $item->quantity);
                $unitCostCents = (int) round($netLineCents / (int) $item->quantity);
                $perItem[] = ['item' => $item, 'qty' => $qty, 'amount' => $amountCents, 'unit_cost' => $unitCostCents];
                $returnCents += $amountCents;
            }

            foreach ($perItem as $entry) {
                $item = $entry['item'];
                DB::table('stock_balances')->insertOrIgnore([
                    'product_id' => $item->product_id, 'location_id' => $location->id, 'quantity' => 0, 'reserved_quantity' => 0,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $balance = DB::table('stock_balances')->where('product_id', $item->product_id)->where('location_id', $location->id)->lockForUpdate()->first();
                if ((int) $balance->quantity - (int) $balance->reserved_quantity < $entry['qty']) {
                    throw ValidationException::withMessages(['items' => 'Stok produk ID '.$item->product_id.' di lokasi ini tidak cukup untuk diretur.']);
                }
                DB::table('stock_balances')->where('id', $balance->id)->decrement('quantity', $entry['qty']);
                DB::table('stock_movements')->insert([
                    'product_id' => $item->product_id, 'location_id' => $location->id, 'movement_type' => 'purchase_return',
                    'quantity' => -$entry['qty'], 'reference_type' => 'purchase_return', 'reference_number' => $locked->purchase_number,
                    'notes' => $reason, 'created_by' => $actorId, 'created_at' => now(),
                ]);
                DB::table('purchase_items')->where('id', $item->id)->increment('returned_quantity', $entry['qty']);
            }

            $owedCents = (int) round((float) $locked->grand_total * 100) - (int) round((float) $locked->returned_amount * 100);
            $returnCents = min($returnCents, max(0, $owedCents));
            $returnId = DB::table('purchase_returns')->insertGetId([
                'return_number' => 'RTR-'.now()->format('Ymd').'-'.Str::upper(Str::random(6)), 'purchase_id' => $locked->id,
                'amount' => $returnCents / 100, 'reason' => $reason, 'returned_by' => $actorId, 'returned_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($perItem as $entry) {
                DB::table('purchase_return_items')->insert([
                    'purchase_return_id' => $returnId, 'purchase_item_id' => $entry['item']->id, 'product_id' => $entry['item']->product_id,
                    'quantity' => $entry['qty'], 'unit_cost' => $entry['unit_cost'] / 100, 'amount' => $entry['amount'] / 100,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $locked->update(['returned_amount' => ((int) round((float) $locked->returned_amount * 100) + $returnCents) / 100]);

            DB::table('audit_logs')->insert([
                'user_id' => $actorId, 'action' => 'purchase.returned', 'subject_type' => Purchase::class, 'subject_id' => $locked->id,
                'after_data' => json_encode(['return_id' => $returnId, 'amount' => $returnCents / 100, 'reason' => $reason]),
                'ip_address' => request()->ip(), 'user_agent' => request()->userAgent(), 'created_at' => now(),
            ]);

            return ['id' => $returnId, 'amount' => $returnCents / 100, 'purchase_returned_total' => ((int) round((float) $locked->returned_amount * 100)) / 100];
        }, 3);
    }
}

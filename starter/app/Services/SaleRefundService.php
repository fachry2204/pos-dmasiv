<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Event;
use App\Models\Location;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Partial refund of a completed sale. Returned units go back to the sale's
 * location; the refund amount follows the sale's own price ratio (so discounts
 * and tax are refunded proportionally); member points are withdrawn pro rata.
 * Promotion/voucher usage is only released by a full void, not by a partial refund.
 */
final class SaleRefundService
{
    /** @param array<int, array{sale_item_id:int, quantity:int}> $lines */
    public function refund(Sale $sale, array $lines, string $method, string $reason, User $actor, User $approver): array
    {
        return DB::transaction(function () use ($sale, $lines, $method, $reason, $actor, $approver): array {
            $locked = Sale::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, ['completed', 'refunded'], true)) {
                throw ValidationException::withMessages(['status' => 'Hanya transaksi selesai yang dapat direfund.']);
            }
            if ($locked->event_id) {
                $event = Event::query()->whereKey($locked->event_id)->lockForUpdate()->first();
                if (! $event || $event->status !== 'active') {
                    throw ValidationException::withMessages(['status' => 'Refund transaksi event hanya dapat dilakukan selama event masih aktif.']);
                }
            }
            $location = Location::query()->whereKey($locked->location_id)->firstOrFail();
            if (! $location->is_active) {
                throw ValidationException::withMessages(['status' => 'Lokasi transaksi sudah tidak aktif.']);
            }

            $items = DB::table('sale_items')->where('sale_id', $locked->id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $linesTotalCents = (int) round((float) $items->sum('line_total') * 100);
            $grandCents = (int) round((float) $locked->grand_total * 100);
            $refundedSoFarCents = (int) round((float) $locked->refunded_amount * 100);
            if ($linesTotalCents < 1) {
                throw ValidationException::withMessages(['items' => 'Transaksi ini tidak memiliki nilai yang dapat direfund.']);
            }

            $requested = [];
            foreach ($lines as $line) {
                $item = $items->get($line['sale_item_id']);
                if (! $item) {
                    throw ValidationException::withMessages(['items' => 'Item tidak termasuk dalam transaksi ini.']);
                }
                $left = (int) $item->quantity - (int) $item->refunded_quantity;
                if ($line['quantity'] < 1 || $line['quantity'] > $left) {
                    throw ValidationException::withMessages(['items' => 'Jumlah refund melebihi sisa yang dapat dikembalikan ('.$left.') untuk '.$item->product_name_snapshot.'.']);
                }
                $requested[$item->id] = ($requested[$item->id] ?? 0) + $line['quantity'];
            }

            $refundCents = 0;
            $perItem = [];
            foreach ($requested as $itemId => $qty) {
                $item = $items->get($itemId);
                $lineCents = (int) round((float) $item->line_total * 100);
                $netCents = (int) round($lineCents * $qty / (int) $item->quantity);
                $amountCents = (int) round($netCents * $grandCents / $linesTotalCents);
                $perItem[$itemId] = ['item' => $item, 'qty' => $qty, 'amount' => $amountCents];
                $refundCents += $amountCents;
            }
            $refundCents = min($refundCents, $grandCents - $refundedSoFarCents);
            if ($refundCents < 1) {
                throw ValidationException::withMessages(['items' => 'Tidak ada nilai yang dapat direfund.']);
            }

            foreach ($perItem as $entry) {
                $item = $entry['item'];
                DB::table('stock_balances')->insertOrIgnore([
                    'product_id' => $item->product_id, 'location_id' => $location->id, 'quantity' => 0, 'reserved_quantity' => 0,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $balance = DB::table('stock_balances')->where('product_id', $item->product_id)->where('location_id', $location->id)->lockForUpdate()->first();
                DB::table('stock_balances')->where('id', $balance->id)->increment('quantity', $entry['qty']);
                DB::table('stock_movements')->insert([
                    'product_id' => $item->product_id, 'location_id' => $location->id, 'movement_type' => 'sale_refund',
                    'quantity' => $entry['qty'], 'reference_type' => 'sale_refund', 'reference_number' => $locked->sale_number,
                    'notes' => $reason, 'created_by' => $actor->id, 'created_at' => now(),
                ]);
                DB::table('sale_items')->where('id', $item->id)->increment('refunded_quantity', $entry['qty']);
            }

            $refund = DB::table('sale_refunds')->insertGetId([
                'refund_number' => 'RFN-'.now()->format('Ymd').'-'.Str::upper(Str::random(6)), 'sale_id' => $locked->id,
                'amount' => $refundCents / 100, 'method' => $method, 'reason' => $reason,
                'refunded_by' => $actor->id, 'approved_by' => $approver->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($perItem as $entry) {
                DB::table('sale_refund_items')->insert([
                    'sale_refund_id' => $refund, 'sale_item_id' => $entry['item']->id, 'product_id' => $entry['item']->product_id,
                    'quantity' => $entry['qty'], 'amount' => $entry['amount'] / 100, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            $pointsWithdrawn = 0;
            if ($locked->customer_id && $locked->points_earned > 0 && $grandCents > 0) {
                $customer = Customer::query()->whereKey($locked->customer_id)->lockForUpdate()->first();
                if ($customer) {
                    $pointsWithdrawn = min((int) floor($locked->points_earned * $refundCents / $grandCents), (int) $customer->points_balance);
                    if ($pointsWithdrawn > 0) {
                        $customer->update(['points_balance' => (int) $customer->points_balance - $pointsWithdrawn]);
                        DB::table('customer_points_ledger')->insert([
                            'customer_id' => $customer->id, 'points_change' => -$pointsWithdrawn, 'balance_after' => $customer->points_balance,
                            'reason' => 'Refund sebagian '.$locked->sale_number, 'reference_number' => $locked->sale_number,
                            'created_by' => $actor->id, 'created_at' => now(),
                        ]);
                    }
                }
            }

            $newRefunded = ($refundedSoFarCents + $refundCents) / 100;
            $fullyRefunded = DB::table('sale_items')->where('sale_id', $locked->id)->whereColumn('refunded_quantity', '<', 'quantity')->doesntExist();
            $locked->update(['refunded_amount' => $newRefunded, 'status' => $fullyRefunded ? 'refunded' : 'completed']);

            DB::table('audit_logs')->insert([
                'user_id' => $actor->id, 'action' => 'sale.refunded', 'subject_type' => Sale::class, 'subject_id' => $locked->id,
                'after_data' => json_encode(['refund_id' => $refund, 'amount' => $refundCents / 100, 'reason' => $reason, 'approved_by' => $approver->id, 'points_withdrawn' => $pointsWithdrawn]),
                'ip_address' => request()->ip(), 'user_agent' => request()->userAgent(), 'created_at' => now(),
            ]);

            return [
                'id' => $refund, 'amount' => $refundCents / 100, 'points_withdrawn' => $pointsWithdrawn,
                'sale_status' => $fullyRefunded ? 'refunded' : 'completed', 'refunded_total' => $newRefunded,
                'items' => array_values(array_map(fn ($e) => ['sale_item_id' => $e['item']->id, 'product_id' => $e['item']->product_id, 'quantity' => $e['qty'], 'amount' => $e['amount'] / 100], $perItem)),
            ];
        }, 3);
    }
}

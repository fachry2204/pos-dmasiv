<?php

namespace App\Services;

use App\Models\Location;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Supplier;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Goods receipt from suppliers. Stock only changes when a purchase is received;
 * a draft can still be edited away by cancelling it.
 */
final class PurchaseService
{
    public function create(array $data, int $actorId): Purchase
    {
        try {
            $purchase = DB::transaction(function () use ($data, $actorId): Purchase {
                $existing = Purchase::query()->where('idempotency_key', $data['idempotency_key'])->first();
                if ($existing) return $this->assertSameRequest($existing, $data, $actorId);

                $supplier = Supplier::query()->findOrFail($data['supplier_id']);
                if (! $supplier->is_active) throw ValidationException::withMessages(['supplier_id' => 'Supplier tidak aktif.']);
                $location = Location::query()->findOrFail($data['location_id']);
                if (! $location->is_active || $location->type !== 'main_store') {
                    throw ValidationException::withMessages(['location_id' => 'Barang dari supplier hanya dapat diterima di gudang/toko utama yang aktif.']);
                }

                $lines = collect($data['items'])->map(fn ($item) => [
                    'product_id' => (int) $item['product_id'], 'quantity' => (int) $item['quantity'],
                    'unit_cost_cents' => $this->toCents((float) $item['unit_cost']),
                ])->sortBy('product_id')->values();
                $subtotalCents = $lines->sum(fn ($line) => $line['unit_cost_cents'] * $line['quantity']);
                $discountCents = $this->toCents((float) ($data['discount_amount'] ?? 0));
                if ($discountCents > $subtotalCents) {
                    throw ValidationException::withMessages(['discount_amount' => 'Diskon faktur tidak boleh melebihi subtotal pembelian.']);
                }

                $purchase = Purchase::query()->create([
                    'purchase_number' => 'PB-'.now()->format('Ymd').'-'.Str::upper(Str::random(6)),
                    'idempotency_key' => $data['idempotency_key'], 'supplier_id' => $supplier->id,
                    'supplier_invoice_number' => $data['supplier_invoice_number'] ?? null, 'location_id' => $location->id,
                    'purchase_date' => $data['purchase_date'], 'due_date' => $data['due_date'] ?? null, 'subtotal' => $subtotalCents / 100,
                    'discount_amount' => $discountCents / 100, 'grand_total' => ($subtotalCents - $discountCents) / 100,
                    'status' => 'draft', 'notes' => $data['notes'] ?? null, 'created_by' => $actorId,
                ]);
                foreach ($lines as $line) {
                    $purchase->items()->create([
                        'product_id' => $line['product_id'], 'quantity' => $line['quantity'],
                        'unit_cost' => $line['unit_cost_cents'] / 100, 'line_total' => $line['unit_cost_cents'] * $line['quantity'] / 100,
                    ]);
                }
                return $purchase;
            }, 3);
        } catch (QueryException $exception) {
            // A concurrent request with the same idempotency key won the race.
            $purchase = Purchase::query()->where('idempotency_key', $data['idempotency_key'])->first();
            if (! $purchase) throw $exception;
            $this->assertSameRequest($purchase, $data, $actorId);
        }

        if (! empty($data['receive_now']) && $purchase->status === 'draft') {
            $received = $this->receive($purchase, $actorId, (bool) ($data['update_cost_price'] ?? true));
            $received->wasRecentlyCreated = $purchase->wasRecentlyCreated;
            return $received;
        }
        return $purchase->load(['items.product', 'supplier', 'location']);
    }

    /** A reused idempotency key must come from the same user with the same contents, otherwise it is refused. */
    private function assertSameRequest(Purchase $existing, array $data, int $actorId): Purchase
    {
        $wanted = collect($data['items'])->map(fn ($i) => (int) $i['product_id'].':'.(int) $i['quantity'].':'.$this->toCents((float) $i['unit_cost']))->sort()->values()->all();
        $stored = $existing->items()->get()->map(fn ($i) => (int) $i->product_id.':'.(int) $i->quantity.':'.$this->toCents((float) $i->unit_cost))->sort()->values()->all();
        $same = (int) $existing->created_by === $actorId && (int) $existing->supplier_id === (int) $data['supplier_id']
            && (int) $existing->location_id === (int) $data['location_id'] && $wanted === $stored;
        if (! $same) {
            throw ValidationException::withMessages(['idempotency_key' => 'Kunci pembelian ini sudah dipakai untuk isi pembelian yang berbeda.']);
        }

        return $existing;
    }

    public function receive(Purchase $purchase, int $actorId, bool $updateCostPrice = true): Purchase
    {
        return DB::transaction(function () use ($purchase, $actorId, $updateCostPrice): Purchase {
            $locked = Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'received') return $locked->load(['items.product', 'supplier', 'location']);
            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages(['status' => 'Pembelian yang dibatalkan tidak dapat diterima.']);
            }
            $location = Location::query()->whereKey($locked->location_id)->firstOrFail();
            if (! $location->is_active) throw ValidationException::withMessages(['location_id' => 'Lokasi penerimaan sudah tidak aktif.']);

            $items = $locked->items()->orderBy('product_id')->get();
            $productIds = $items->pluck('product_id')->unique()->values()->all();
            $products = Product::query()->whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($productIds as $productId) {
                DB::table('stock_balances')->insertOrIgnore([
                    'product_id' => $productId, 'location_id' => $location->id, 'quantity' => 0,
                    'reserved_quantity' => 0, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $onHand = DB::table('stock_balances')->whereIn('product_id', $productIds)->orderBy('product_id')->orderBy('location_id')
                ->lockForUpdate()->get()->groupBy('product_id')->map(fn ($rows) => (int) $rows->sum('quantity'));

            $subtotalCents = $this->toCents((float) $locked->subtotal);
            $discountCents = $this->toCents((float) $locked->discount_amount);
            $costChanges = [];
            foreach ($items as $item) {
                $lineCents = $this->toCents((float) $item->line_total);
                $netLineCents = $subtotalCents > 0 ? $lineCents - intdiv($lineCents * $discountCents, $subtotalCents) : $lineCents;
                $balance = DB::table('stock_balances')->where('product_id', $item->product_id)->where('location_id', $location->id)->first();
                DB::table('stock_balances')->where('id', $balance->id)->increment('quantity', $item->quantity);
                DB::table('stock_movements')->insert([
                    'product_id' => $item->product_id, 'location_id' => $location->id, 'movement_type' => 'purchase_in',
                    'quantity' => $item->quantity, 'reference_type' => 'purchase', 'reference_number' => $locked->purchase_number,
                    'notes' => $locked->supplier_invoice_number ? 'Faktur '.$locked->supplier_invoice_number : null,
                    'created_by' => $actorId, 'created_at' => now(),
                ]);

                if ($updateCostPrice) {
                    $product = $products->get($item->product_id);
                    $oldQty = max(0, (int) ($onHand->get($item->product_id) ?? 0));
                    $oldCostCents = $this->toCents((float) $product->cost_price);
                    $newQty = $oldQty + $item->quantity;
                    $newCostCents = (int) round(($oldQty * $oldCostCents + $netLineCents) / $newQty);
                    if ($newCostCents !== $oldCostCents) {
                        $costChanges[$product->id] = ['from' => $oldCostCents / 100, 'to' => $newCostCents / 100];
                        $product->update(['cost_price' => $newCostCents / 100]);
                    }
                    // Several lines of the same product in one receipt keep averaging correctly.
                    $onHand->put($item->product_id, $newQty);
                }
            }

            $locked->update(['status' => 'received', 'received_at' => now(), 'received_by' => $actorId]);
            DB::table('audit_logs')->insert([
                'user_id' => $actorId, 'action' => 'purchase.received', 'subject_type' => Purchase::class, 'subject_id' => $locked->id,
                'after_data' => json_encode(['purchase_number' => $locked->purchase_number, 'grand_total' => $locked->grand_total, 'cost_changes' => $costChanges]),
                'ip_address' => request()->ip(), 'user_agent' => request()->userAgent(), 'created_at' => now(),
            ]);
            return $locked->fresh(['items.product', 'supplier', 'location', 'receiver']);
        }, 3);
    }

    public function cancel(Purchase $purchase, int $actorId): Purchase
    {
        return DB::transaction(function () use ($purchase, $actorId): Purchase {
            $locked = Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages(['status' => 'Hanya pembelian draft yang dapat dibatalkan. Untuk barang yang sudah diterima, gunakan penyesuaian stok keluar.']);
            }
            $locked->update(['status' => 'cancelled']);
            DB::table('audit_logs')->insert([
                'user_id' => $actorId, 'action' => 'purchase.cancelled', 'subject_type' => Purchase::class, 'subject_id' => $locked->id,
                'after_data' => json_encode(['purchase_number' => $locked->purchase_number]),
                'ip_address' => request()->ip(), 'user_agent' => request()->userAgent(), 'created_at' => now(),
            ]);
            return $locked->fresh(['items.product', 'supplier', 'location']);
        }, 3);
    }

    private function toCents(float $amount): int { return (int) round($amount * 100); }
}

<?php

namespace App\Services;

use App\Models\Location;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class StockAdjustmentService
{
    public function adjust(array $data, int $actorId): array
    {
        return DB::transaction(function () use ($data, $actorId): array {
            $product = Product::query()->whereKey($data['product_id'])->lockForUpdate()->firstOrFail();
            $location = Location::query()->whereKey($data['location_id'])->lockForUpdate()->firstOrFail();
            if (! $product->is_active || ! $location->is_active) {
                throw ValidationException::withMessages(['product_id' => 'Produk dan lokasi harus aktif.']);
            }
            DB::table('stock_balances')->insertOrIgnore([
                'product_id' => $product->id, 'location_id' => $location->id, 'quantity' => 0, 'reserved_quantity' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $balance = DB::table('stock_balances')->where('product_id', $product->id)->where('location_id', $location->id)->lockForUpdate()->first();
            $quantity = (int) $data['quantity'];
            $direction = $data['direction'];
            $signedQuantity = $direction === 'in' ? $quantity : -$quantity;
            if ($direction === 'out' && (int) $balance->quantity - (int) $balance->reserved_quantity < $quantity) {
                throw ValidationException::withMessages(['quantity' => 'Stok tersedia tidak mencukupi untuk penyesuaian keluar.']);
            }
            DB::table('stock_balances')->where('id', $balance->id)->increment('quantity', $signedQuantity);
            $reference = 'ADJ-'.now()->format('Ymd').'-'.Str::upper(Str::random(6));
            DB::table('stock_movements')->insert([
                'product_id' => $product->id, 'location_id' => $location->id, 'movement_type' => $data['movement_type'],
                'quantity' => $signedQuantity, 'reference_type' => 'stock_adjustment', 'reference_number' => $reference,
                'notes' => $data['notes'], 'created_by' => $actorId, 'created_at' => now(),
            ]);
            DB::table('audit_logs')->insert([
                'user_id' => $actorId, 'action' => 'inventory.adjusted', 'subject_type' => Product::class, 'subject_id' => $product->id,
                'after_data' => json_encode(['location_id' => $location->id, 'quantity_change' => $signedQuantity, 'reference' => $reference, 'reason' => $data['notes']]),
                'ip_address' => request()->ip(), 'user_agent' => request()->userAgent(), 'created_at' => now(),
            ]);
            return [
                'reference_number' => $reference, 'product' => $product, 'location' => $location,
                'quantity_change' => $signedQuantity, 'balance_after' => (int) $balance->quantity + $signedQuantity,
            ];
        }, 3);
    }
}

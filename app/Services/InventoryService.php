<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Inventory operations are serialized per product/location using row locks.
 * Caller must pass an authenticated actor id and unique document reference.
 */
final class InventoryService
{
    public function transfer(int $productId, int $fromLocationId, int $toLocationId, int $quantity, int $actorId, string $reference): void
    {
        if ($quantity < 1 || $fromLocationId === $toLocationId) {
            throw ValidationException::withMessages(['quantity' => 'Jumlah transfer atau lokasi tidak valid.']);
        }
        DB::transaction(function () use ($productId, $fromLocationId, $toLocationId, $quantity, $actorId, $reference): void {
            $locationIds = [$fromLocationId, $toLocationId];
            sort($locationIds);
            foreach ($locationIds as $locationId) {
                DB::table('stock_balances')->insertOrIgnore([
                    'product_id' => $productId, 'location_id' => $locationId, 'quantity' => 0, 'reserved_quantity' => 0,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $balances = DB::table('stock_balances')->where('product_id', $productId)->whereIn('location_id', $locationIds)
                ->orderBy('location_id')->lockForUpdate()->get()->keyBy('location_id');
            $source = $balances->get($fromLocationId);
            $destination = $balances->get($toLocationId);
            if (! $source || ! $destination || (int) $source->quantity < $quantity) {
                throw ValidationException::withMessages(['quantity' => 'Stok lokasi asal tidak mencukupi.']);
            }
            DB::table('stock_balances')->where('id', $source->id)->decrement('quantity', $quantity);
            DB::table('stock_balances')->where('id', $destination->id)->increment('quantity', $quantity);
            $this->movement($productId, $fromLocationId, 'transfer_out', -$quantity, $actorId, $reference, $toLocationId);
            $this->movement($productId, $toLocationId, 'transfer_in', $quantity, $actorId, $reference, $fromLocationId);
        }, 3);
    }

    public function deductForSale(int $productId, int $locationId, int $quantity, int $actorId, string $saleNumber): void
    {
        if ($quantity < 1) throw ValidationException::withMessages(['quantity' => 'Jumlah penjualan harus lebih dari nol.']);
        DB::transaction(function () use ($productId, $locationId, $quantity, $actorId, $saleNumber): void {
            $balance = $this->lockedBalance($productId, $locationId);
            if ((int) $balance->quantity < $quantity) throw ValidationException::withMessages(['quantity' => 'Stok tidak mencukupi pada lokasi transaksi.']);
            DB::table('stock_balances')->where('id', $balance->id)->decrement('quantity', $quantity);
            $this->movement($productId, $locationId, 'sale', -$quantity, $actorId, $saleNumber);
        }, 3);
    }

    private function lockedBalance(int $productId, int $locationId): object
    {
        $balance = DB::table('stock_balances')->where('product_id', $productId)->where('location_id', $locationId)->lockForUpdate()->first();
        if (! $balance) throw ValidationException::withMessages(['stock' => 'Saldo stok untuk produk di lokasi ini belum tersedia.']);
        return $balance;
    }

    private function movement(int $productId, int $locationId, string $type, int $quantity, int $actorId, string $reference, ?int $relatedLocationId = null): void
    {
        DB::table('stock_movements')->insert([
            'product_id' => $productId, 'location_id' => $locationId, 'related_location_id' => $relatedLocationId,
            'movement_type' => $type, 'quantity' => $quantity, 'reference_type' => 'document',
            'reference_number' => $reference, 'notes' => null, 'created_by' => $actorId, 'created_at' => now(),
        ]);
    }
}

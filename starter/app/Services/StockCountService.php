<?php

namespace App\Services;

use App\Models\StockCount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Physical stock count (opname) for one location. The system quantities are
 * snapshotted when the count starts. Finalizing applies the differences only if
 * no stock at that location has moved since the snapshot; otherwise the count
 * is stale and must be restarted, so sales made during counting are never
 * misattributed as losses or gains.
 */
final class StockCountService
{
    public function start(int $locationId, ?string $notes, int $actorId): StockCount
    {
        return DB::transaction(function () use ($locationId, $notes, $actorId): StockCount {
            $location = DB::table('locations')->where('id', $locationId)->first();
            if (! $location || ! $location->is_active) {
                throw ValidationException::withMessages(['location_id' => 'Lokasi tidak aktif atau tidak ditemukan.']);
            }
            $openExists = StockCount::query()->where('location_id', $locationId)->where('status', 'draft')->exists();
            if ($openExists) {
                throw ValidationException::withMessages(['location_id' => 'Masih ada stok opname yang belum difinalisasi untuk lokasi ini.']);
            }
            $count = StockCount::query()->create([
                'count_number' => 'SO-'.now()->format('Ymd').'-'.Str::upper(Str::random(6)), 'location_id' => $locationId,
                'status' => 'draft', 'notes' => $notes, 'created_by' => $actorId,
            ]);
            $balances = DB::table('stock_balances')->where('location_id', $locationId)->orderBy('product_id')->get();
            foreach ($balances as $balance) {
                DB::table('stock_count_items')->insert([
                    'stock_count_id' => $count->id, 'product_id' => $balance->product_id, 'system_quantity' => (int) $balance->quantity,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            return $count->load('items.product');
        });
    }

    /** @param array<int, array{product_id:int, counted_quantity:int|null, notes?:string|null}> $lines */
    public function record(StockCount $count, array $lines): StockCount
    {
        return DB::transaction(function () use ($count, $lines): StockCount {
            $locked = StockCount::query()->whereKey($count->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages(['status' => 'Stok opname ini sudah difinalisasi atau dibatalkan.']);
            }
            foreach ($lines as $line) {
                $item = DB::table('stock_count_items')->where('stock_count_id', $locked->id)->where('product_id', $line['product_id'])->first();
                if (! $item) {
                    throw ValidationException::withMessages(['items' => 'Produk ID '.$line['product_id'].' tidak termasuk dalam stok opname ini.']);
                }
                $counted = $line['counted_quantity'];
                if ($counted !== null && $counted < 0) {
                    throw ValidationException::withMessages(['items' => 'Jumlah hitung tidak boleh negatif.']);
                }
                DB::table('stock_count_items')->where('id', $item->id)->update([
                    'counted_quantity' => $counted, 'notes' => $line['notes'] ?? null, 'updated_at' => now(),
                ]);
            }
            return $locked->load('items.product');
        });
    }

    public function finalize(StockCount $count, int $actorId): StockCount
    {
        return DB::transaction(function () use ($count, $actorId): StockCount {
            $locked = StockCount::query()->whereKey($count->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages(['status' => 'Stok opname ini sudah difinalisasi atau dibatalkan.']);
            }
            $items = DB::table('stock_count_items')->where('stock_count_id', $locked->id)->orderBy('product_id')->get();
            $missing = $items->whereNull('counted_quantity')->pluck('product_id')->all();
            if ($missing) {
                throw ValidationException::withMessages(['items' => 'Semua produk harus dihitung sebelum finalisasi (belum: '.count($missing).' produk).']);
            }

            $productIds = $items->pluck('product_id')->all();
            foreach ($productIds as $productId) {
                DB::table('stock_balances')->insertOrIgnore([
                    'product_id' => $productId, 'location_id' => $locked->location_id, 'quantity' => 0,
                    'reserved_quantity' => 0, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $balances = DB::table('stock_balances')->where('location_id', $locked->location_id)->whereIn('product_id', $productIds)
                ->orderBy('product_id')->lockForUpdate()->get()->keyBy('product_id');

            $moved = [];
            foreach ($items as $item) {
                if ((int) $balances->get($item->product_id)->quantity !== (int) $item->system_quantity) {
                    $moved[] = $item->product_id;
                }
            }
            if ($moved) {
                throw ValidationException::withMessages(['stock' => 'Stok berubah sejak opname dimulai ('.count($moved).' produk). Batalkan dan mulai opname baru.']);
            }

            foreach ($items as $item) {
                $difference = (int) $item->counted_quantity - (int) $item->system_quantity;
                DB::table('stock_count_items')->where('id', $item->id)->update(['difference' => $difference, 'updated_at' => now()]);
                if ($difference === 0) continue;
                DB::table('stock_balances')->where('id', $balances->get($item->product_id)->id)->update(['quantity' => (int) $item->counted_quantity, 'updated_at' => now()]);
                DB::table('stock_movements')->insert([
                    'product_id' => $item->product_id, 'location_id' => $locked->location_id, 'movement_type' => 'stock_count',
                    'quantity' => $difference, 'reference_type' => 'stock_count', 'reference_number' => $locked->count_number,
                    'notes' => 'Selisih hitung fisik', 'created_by' => $actorId, 'created_at' => now(),
                ]);
            }

            $locked->update(['status' => 'finalized', 'finalized_by' => $actorId, 'finalized_at' => now()]);
            DB::table('audit_logs')->insert([
                'user_id' => $actorId, 'action' => 'stock.counted', 'subject_type' => StockCount::class, 'subject_id' => $locked->id,
                'after_data' => json_encode(['count_number' => $locked->count_number, 'adjusted_products' => $items->filter(fn ($i) => (int) $i->difference !== 0)->count()]),
                'ip_address' => request()->ip(), 'user_agent' => request()->userAgent(), 'created_at' => now(),
            ]);
            return $locked->load('items.product');
        }, 3);
    }

    public function cancel(StockCount $count, int $actorId): StockCount
    {
        $locked = StockCount::query()->whereKey($count->id)->lockForUpdate()->firstOrFail();
        if ($locked->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'Hanya stok opname draft yang dapat dibatalkan.']);
        }
        $locked->update(['status' => 'cancelled']);
        DB::table('audit_logs')->insert([
            'user_id' => $actorId, 'action' => 'stock.count_cancelled', 'subject_type' => StockCount::class, 'subject_id' => $locked->id,
            'after_data' => json_encode(['count_number' => $locked->count_number]), 'ip_address' => request()->ip(), 'user_agent' => request()->userAgent(), 'created_at' => now(),
        ]);
        return $locked;
    }
}

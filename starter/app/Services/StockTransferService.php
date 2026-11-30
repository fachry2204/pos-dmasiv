<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Location;
use App\Models\StockTransfer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class StockTransferService
{
    /**
     * Dispatch stock from one location. The source balance is reduced immediately;
     * destination stock is increased only when the receiving location confirms it.
     */
    public function createAndDispatch(array $data, int $actorId): StockTransfer
    {
        $fingerprint = $this->requestFingerprint($data);
        try {
            return DB::transaction(function () use ($data, $actorId, $fingerprint): StockTransfer {
                $existing = StockTransfer::query()->where('idempotency_key', $data['idempotency_key'])
                    ->with(['items', 'fromLocation', 'toLocation'])->first();
                if ($existing) {
                    if (! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
                        throw ValidationException::withMessages(['idempotency_key' => 'Kunci transfer ini sudah dipakai untuk isi transfer yang berbeda.']);
                    }
                    return $existing;
                }
                $fromId = (int) $data['from_location_id'];
                $toId = (int) $data['to_location_id'];
                if ($fromId === $toId) throw ValidationException::withMessages(['to_location_id' => 'Lokasi asal dan tujuan tidak boleh sama.']);
                $from = Location::query()->findOrFail($fromId);
                $to = Location::query()->findOrFail($toId);
                if (! $from->is_active || ! $to->is_active) throw ValidationException::withMessages(['location' => 'Lokasi asal dan tujuan harus aktif.']);
                if ($to->type === 'event') {
                    $event = Event::query()->where('location_id', $to->id)->first();
                    if (! $event || ! in_array($event->status, ['prepared', 'active'], true)) {
                        throw ValidationException::withMessages(['to_location_id' => 'Stok hanya dapat dikirim ke event yang sudah disiapkan atau sedang aktif.']);
                    }
                }
                $items = collect($data['items'])->map(fn ($item) => [
                    'product_id' => (int) $item['product_id'], 'quantity' => (int) $item['quantity'],
                ])->sortBy('product_id')->values();
                $transfer = StockTransfer::query()->create([
                    'transfer_number' => 'TRF-'.now()->format('Ymd').'-'.Str::upper(Str::random(6)),
                    'idempotency_key' => $data['idempotency_key'], 'request_fingerprint' => $fingerprint,
                    'from_location_id' => $fromId, 'to_location_id' => $toId, 'status' => 'draft',
                    'transferred_at' => now(), 'notes' => $data['notes'] ?? null, 'created_by' => $actorId, 'approved_by' => $actorId,
                ]);
                foreach ($items as $item) {
                    $transfer->items()->create($item);
                    DB::table('stock_balances')->insertOrIgnore([
                        'product_id' => $item['product_id'], 'location_id' => $fromId,
                        'quantity' => 0, 'reserved_quantity' => 0, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                $productIds = $items->pluck('product_id')->all();
                $balances = DB::table('stock_balances')->where('location_id', $fromId)->whereIn('product_id', $productIds)
                    ->orderBy('product_id')->lockForUpdate()->get()->keyBy('product_id');
                foreach ($items as $item) {
                    $balance = $balances->get($item['product_id']);
                    if (! $balance || (int) $balance->quantity - (int) $balance->reserved_quantity < $item['quantity']) {
                        throw ValidationException::withMessages(['items' => 'Stok tersedia tidak mencukupi untuk produk ID '.$item['product_id'].'.']);
                    }
                    DB::table('stock_balances')->where('id', $balance->id)->decrement('quantity', $item['quantity']);
                    $this->movement($item['product_id'], $fromId, $toId, 'transfer_out', -$item['quantity'], $transfer->transfer_number, $actorId);
                }
                $transfer->update(['status' => 'shipped']);
                return $transfer->load(['items.product', 'fromLocation', 'toLocation']);
            }, 3);
        } catch (QueryException $exception) {
            $existing = StockTransfer::query()->where('idempotency_key', $data['idempotency_key'])
                ->with(['items.product', 'fromLocation', 'toLocation'])->first();
            if (! $existing) throw $exception;
            if (! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
                throw ValidationException::withMessages(['idempotency_key' => 'Kunci transfer ini sudah dipakai untuk isi transfer yang berbeda.']);
            }
            return $existing;
        }
    }

    private function requestFingerprint(array $data): string
    {
        $items = collect($data['items'])->map(fn ($item) => [
            'product_id' => (int) $item['product_id'], 'quantity' => (int) $item['quantity'],
        ])->sortBy('product_id')->values()->all();
        return hash('sha256', json_encode([
            'from_location_id' => (int) $data['from_location_id'], 'to_location_id' => (int) $data['to_location_id'],
            'notes' => (string) ($data['notes'] ?? ''), 'items' => $items,
        ], JSON_THROW_ON_ERROR));
    }

    public function receiveAll(StockTransfer $transfer, int $actorId): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $actorId): StockTransfer {
            $locked = StockTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'received') return $locked->load(['items.product', 'fromLocation', 'toLocation']);
            if ($locked->status !== 'shipped') {
                throw ValidationException::withMessages(['status' => 'Hanya transfer berstatus dikirim yang dapat diterima.']);
            }
            $destination = Location::query()->whereKey($locked->to_location_id)->lockForUpdate()->firstOrFail();
            if ($destination->type === 'event') {
                $event = Event::query()->where('location_id', $destination->id)->lockForUpdate()->first();
                if (! $event || ! in_array($event->status, ['prepared', 'active'], true) || ! $destination->is_active) {
                    throw ValidationException::withMessages(['to_location_id' => 'Event tujuan sudah tidak aktif sehingga transfer tidak dapat diterima.']);
                }
            }
            $items = $locked->items()->orderBy('product_id')->get();
            foreach ($items as $item) {
                $remaining = (int) $item->quantity - (int) $item->received_quantity;
                if ($remaining < 1) continue;
                DB::table('stock_balances')->insertOrIgnore([
                    'product_id' => $item->product_id, 'location_id' => $locked->to_location_id,
                    'quantity' => 0, 'reserved_quantity' => 0, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $balance = DB::table('stock_balances')->where('product_id', $item->product_id)
                    ->where('location_id', $locked->to_location_id)->lockForUpdate()->first();
                DB::table('stock_balances')->where('id', $balance->id)->increment('quantity', $remaining);
                $item->update(['received_quantity' => $item->quantity]);
                $this->movement($item->product_id, $locked->to_location_id, $locked->from_location_id, 'transfer_in', $remaining, $locked->transfer_number, $actorId);
            }
            $locked->update(['status' => 'received']);
            return $locked->fresh(['items.product', 'fromLocation', 'toLocation']);
        }, 3);
    }

    private function movement(int $productId, int $locationId, int $relatedLocationId, string $type, int $quantity, string $reference, int $actorId): void
    {
        DB::table('stock_movements')->insert([
            'product_id' => $productId, 'location_id' => $locationId, 'related_location_id' => $relatedLocationId,
            'movement_type' => $type, 'quantity' => $quantity, 'reference_type' => 'stock_transfer',
            'reference_number' => $reference, 'created_by' => $actorId, 'created_at' => now(),
        ]);
    }
}

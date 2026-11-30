<?php

namespace App\Services;

use App\Models\Event;
use App\Models\EventClosing;
use App\Models\EventClosingItem;
use App\Models\Location;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EventClosingService
{
    public function submit(Event $event, array $data, int $actorId): EventClosing
    {
        return DB::transaction(function () use ($event, $data, $actorId): EventClosing {
            $lockedEvent = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            if (! in_array($lockedEvent->status, ['active', 'prepared'], true)) {
                throw ValidationException::withMessages(['status' => 'Event tidak berada dalam status yang dapat ditutup.']);
            }
            if ($lockedEvent->sales()->where('status', 'draft')->exists()) {
                throw ValidationException::withMessages(['sales' => 'Masih ada transaksi penjualan yang belum selesai.']);
            }
            $pendingTransfer = DB::table('stock_transfers')->where('status', 'shipped')
                ->where(fn ($query) => $query->where('to_location_id', $lockedEvent->location_id)->orWhere('from_location_id', $lockedEvent->location_id))
                ->exists();
            if ($pendingTransfer) {
                throw ValidationException::withMessages(['transfers' => 'Masih ada transfer stok event yang belum diterima. Selesaikan penerimaan transfer sebelum menutup event.']);
            }
            if ($lockedEvent->closing()->exists()) {
                throw ValidationException::withMessages(['closing' => 'Dokumen penutupan event sudah pernah dibuat.']);
            }
            $balances = DB::table('stock_balances')->where('location_id', $lockedEvent->location_id)->where('quantity', '>', 0)
                ->orderBy('product_id')->lockForUpdate()->get()->keyBy('product_id');
            $input = collect($data['items'])->keyBy(fn ($item) => (int) $item['product_id']);
            $systemProductIds = $balances->keys()->map(fn ($id) => (int) $id)->sort()->values()->all();
            $inputProductIds = $input->keys()->map(fn ($id) => (int) $id)->sort()->values()->all();
            if ($systemProductIds !== $inputProductIds) throw ValidationException::withMessages(['items' => 'Daftar produk harus mencakup seluruh produk yang masih memiliki stok di event.']);
            $closing = EventClosing::query()->create([
                'event_id' => $lockedEvent->id, 'status' => 'submitted', 'submitted_by' => $actorId,
                'submitted_at' => now(), 'notes' => $data['notes'] ?? null,
            ]);
            foreach ($balances as $productId => $balance) {
                $entry = $input->get((int) $productId);
                $systemQuantity = (int) $balance->quantity;
                $countedQuantity = (int) $entry['counted_quantity'];
                $returnQuantity = (int) $entry['return_quantity'];
                $damagedQuantity = (int) $entry['damaged_quantity'];
                $missingQuantity = $systemQuantity - $countedQuantity;
                if ($countedQuantity > $systemQuantity || $returnQuantity + $damagedQuantity !== $countedQuantity) {
                    throw ValidationException::withMessages(['items' => 'Hitung fisik, retur layak jual, dan barang rusak tidak sesuai untuk produk ID '.$productId.'.']);
                }
                if (($damagedQuantity > 0 || $missingQuantity > 0) && empty($entry['notes'])) {
                    throw ValidationException::withMessages(['items' => 'Berikan catatan untuk barang rusak atau hilang pada produk ID '.$productId.'.']);
                }
                EventClosingItem::query()->create([
                    'event_closing_id' => $closing->id, 'product_id' => $productId, 'system_quantity' => $systemQuantity,
                    'counted_quantity' => $countedQuantity, 'return_quantity' => $returnQuantity,
                    'damaged_quantity' => $damagedQuantity, 'missing_quantity' => $missingQuantity, 'notes' => $entry['notes'] ?? null,
                ]);
            }
            $lockedEvent->update(['status' => 'closing']);
            DB::table('audit_logs')->insert([
                'user_id' => $actorId, 'action' => 'event.closing.submitted', 'subject_type' => Event::class, 'subject_id' => $lockedEvent->id,
                'after_data' => json_encode(['event_code' => $lockedEvent->event_code, 'closing_id' => $closing->id]),
                'ip_address' => request()->ip(), 'user_agent' => request()->userAgent(), 'created_at' => now(),
            ]);
            return $closing->fresh(['items.product', 'event']);
        }, 3);
    }

    public function approve(EventClosing $closing, int $actorId): EventClosing
    {
        return DB::transaction(function () use ($closing, $actorId): EventClosing {
            $lockedClosing = EventClosing::query()->whereKey($closing->id)->lockForUpdate()->firstOrFail();
            if ($lockedClosing->status === 'approved') return $lockedClosing->load(['items.product', 'event']);
            if ($lockedClosing->status !== 'submitted') {
                throw ValidationException::withMessages(['status' => 'Dokumen penutupan belum diajukan atau tidak dapat disetujui.']);
            }
            $event = Event::query()->whereKey($lockedClosing->event_id)->lockForUpdate()->firstOrFail();
            $mainStore = Location::query()->where('type', 'main_store')->where('is_active', true)->firstOrFail();
            $items = $lockedClosing->items()->orderBy('product_id')->get();
            foreach ($items as $item) {
                $eventBalance = DB::table('stock_balances')->where('product_id', $item->product_id)
                    ->where('location_id', $event->location_id)->lockForUpdate()->first();
                if (! $eventBalance || (int) $eventBalance->quantity !== (int) $item->system_quantity) {
                    throw ValidationException::withMessages(['stock' => 'Stok event berubah setelah penutupan diajukan. Batalkan dan lakukan penghitungan ulang.']);
                }
                DB::table('stock_balances')->insertOrIgnore([
                    'product_id' => $item->product_id, 'location_id' => $mainStore->id, 'quantity' => 0,
                    'reserved_quantity' => 0, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $storeBalance = DB::table('stock_balances')->where('product_id', $item->product_id)
                    ->where('location_id', $mainStore->id)->lockForUpdate()->first();
                DB::table('stock_balances')->where('id', $eventBalance->id)->decrement('quantity', $item->system_quantity);
                if ($item->return_quantity > 0) {
                    DB::table('stock_balances')->where('id', $storeBalance->id)->increment('quantity', $item->return_quantity);
                    $this->movement($item->product_id, $event->location_id, $mainStore->id, 'event_return_out', -$item->return_quantity, $event->event_code, $actorId);
                    $this->movement($item->product_id, $mainStore->id, $event->location_id, 'event_return_in', $item->return_quantity, $event->event_code, $actorId);
                }
                if ($item->damaged_quantity > 0) $this->movement($item->product_id, $event->location_id, $mainStore->id, 'damaged_out', -$item->damaged_quantity, $event->event_code, $actorId);
                if ($item->missing_quantity > 0) $this->movement($item->product_id, $event->location_id, $mainStore->id, 'loss_out', -$item->missing_quantity, $event->event_code, $actorId);
            }
            $lockedClosing->update(['status' => 'approved', 'approved_by' => $actorId, 'approved_at' => now()]);
            $event->update(['status' => 'closed', 'closed_at' => now(), 'closed_by' => $actorId]);
            Location::query()->whereKey($event->location_id)->update(['is_active' => false]);
            DB::table('audit_logs')->insert([
                'user_id' => $actorId, 'action' => 'event.closing.approved', 'subject_type' => Event::class, 'subject_id' => $event->id,
                'after_data' => json_encode(['event_code' => $event->event_code, 'closing_id' => $lockedClosing->id]),
                'ip_address' => request()->ip(), 'user_agent' => request()->userAgent(), 'created_at' => now(),
            ]);
            return $lockedClosing->fresh(['items.product', 'event']);
        }, 3);
    }

    private function movement(int $productId, int $locationId, int $relatedLocationId, string $type, int $quantity, string $reference, int $actorId): void
    {
        DB::table('stock_movements')->insert([
            'product_id' => $productId, 'location_id' => $locationId, 'related_location_id' => $relatedLocationId,
            'movement_type' => $type, 'quantity' => $quantity, 'reference_type' => 'event_closing',
            'reference_number' => $reference, 'created_by' => $actorId, 'created_at' => now(),
        ]);
    }
}

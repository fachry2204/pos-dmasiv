<?php

namespace App\Http\Controllers\Api;

use App\Models\OfflineGrant;
use App\Models\PosDevice;
use App\Models\Sale;
use App\Services\SaleCheckoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class OfflineSyncController
{
    public function store(Request $request, SaleCheckoutService $service): JsonResponse
    {
        $data = $request->validate([
            'device_uuid' => ['required', 'uuid'],
            'local_transaction_id' => ['required', 'uuid'],
            'local_created_at' => ['required', 'date'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'payments' => ['required', 'array', 'min:1'],
            'payments.*.method' => ['required', 'in:cash'],
            'payments.*.amount' => ['required', 'numeric', 'min:0'],
            'payments.*.reference_number' => ['nullable', 'string', 'max:100'],
        ]);

        $device = PosDevice::query()->where('uuid', $data['device_uuid'])->firstOrFail();
        abort_if($device->revoked_at !== null, 410, 'Perangkat sudah dicabut. Transaksi offline perlu ditinjau oleh Admin.');

        $deviceToken = (string) $request->header('X-POS-Device-Token');
        abort_unless($deviceToken !== '' && hash_equals($device->device_token_hash, hash('sha256', $deviceToken)), 401, 'Kredensial perangkat tidak valid.');

        $grantToken = (string) $request->header('X-POS-Offline-Grant');
        abort_unless($grantToken !== '', 401, 'Offline grant tidak ditemukan.');

        $grant = OfflineGrant::query()
            ->where('pos_device_id', $device->id)
            ->where('token_hash', hash('sha256', $grantToken))
            ->whereNull('revoked_at')
            ->with('event')
            ->firstOrFail();

        // Compare absolute instants, not timezone-formatted Eloquent casts. MySQL
        // TIMESTAMP values are stored in UTC while local POS clocks include offsets.
        $localCreatedAt = \Illuminate\Support\Carbon::parse($data['local_created_at'])->utc();
        $grantIssuedAt = \Illuminate\Support\Carbon::parse($grant->getRawOriginal('issued_at'), 'UTC');
        $grantExpiresAt = \Illuminate\Support\Carbon::parse($grant->getRawOriginal('expires_at'), 'UTC');
        if ($localCreatedAt->lt($grantIssuedAt) || $localCreatedAt->gt($grantExpiresAt) || $localCreatedAt->gt(now('UTC')->addMinutes(5))) {
            throw ValidationException::withMessages([
                'local_created_at' => 'Waktu transaksi berada di luar masa berlaku offline grant.',
            ]);
        }

        $localIdCollision = Sale::query()->where('local_transaction_id', $data['local_transaction_id'])
            ->where('pos_device_id', '!=', $device->id)->exists();
        abort_if($localIdCollision, 409, 'ID transaksi lokal sudah digunakan oleh perangkat lain.');

        $channel = $grant->event_id ? 'event' : 'store';
        $payload = [
            'idempotency_key' => 'OFFLINE-'.$device->uuid.'-'.$data['local_transaction_id'],
            'channel' => $channel,
            'event_id' => $grant->event_id,
            'sales_person_id' => $grant->event_id ? $grant->user_id : null,
            'customer_id' => null,
            'promotion_code' => null,
            'voucher_code' => null,
            'notes' => 'Offline transaction '.$data['local_transaction_id'],
            'items' => $data['items'],
            'payments' => $data['payments'],
        ];

        $sale = $service->checkout($grant->user, $payload, [
            'device_id' => $device->id,
            'local_transaction_id' => $data['local_transaction_id'],
            'location_id' => $grant->location_id,
            'event_id' => $grant->event_id,
            'local_created_at' => $localCreatedAt->toIso8601String(),
        ]);

        if ($sale->wasRecentlyCreated) {
            DB::transaction(function () use ($device): void {
                $locked = PosDevice::query()->whereKey($device->id)->lockForUpdate()->first();
                $locked->forceFill([
                'pending_transactions_count' => max(0, (int) $locked->pending_transactions_count - 1),
                'last_sync_at' => now(),
                'last_seen_at' => now(),
                ])->save();
            });
        }

        return response()->json(['sale' => $sale, 'duplicate' => ! $sale->wasRecentlyCreated], $sale->wasRecentlyCreated ? 201 : 200);
    }
}

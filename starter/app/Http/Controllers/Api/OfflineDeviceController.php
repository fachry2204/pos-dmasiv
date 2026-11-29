<?php

namespace App\Http\Controllers\Api;

use App\Models\PosDevice;
use Illuminate\Support\Str;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class OfflineDeviceController
{
    private function authorizeManagement(Request $request): void
    {
        abort_unless($request->user()->can('inventory.manage') || $request->user()->can('users.manage'), 403);
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorizeManagement($request);

        return response()->json([
            'data' => PosDevice::query()->with('registrant:id,name')
                ->withCount('sales')
                ->orderByDesc('last_seen_at')
                ->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeManagement($request);

        $data = $request->validate([
            'uuid' => ['required', 'uuid', 'unique:pos_devices,uuid'],
            'name' => ['required', 'string', 'max:120'],
            'platform' => ['nullable', 'string', 'max:80'],
        ]);

        $deviceToken = Str::random(64);
        $device = PosDevice::query()->create([
            ...$data,
            'device_token_hash' => hash('sha256', $deviceToken),
            'registered_by' => $request->user()->id,
            'last_seen_at' => now(),
        ]);

        return response()->json([
            'device' => $device->load('registrant:id,name'),
            'device_token' => $deviceToken,
        ], 201);
    }

    public function revoke(Request $request, PosDevice $device): JsonResponse
    {
        $this->authorizeManagement($request);

        if ($device->pending_transactions_count > 0) {
            return response()->json([
                'message' => 'Perangkat masih melaporkan transaksi lokal yang belum tersinkronisasi. Selesaikan atau rekonsiliasi transaksi sebelum mencabut perangkat.',
                'pending_transactions_count' => $device->pending_transactions_count,
            ], 409);
        }

        $device->forceFill(['revoked_at' => now()])->save();

        return response()->json(['message' => 'Perangkat berhasil dicabut.', 'device' => $device]);
    }

    public function heartbeat(Request $request, PosDevice $device): JsonResponse
    {
        abort_unless($request->user()->can('pos.store') || $request->user()->can('pos.event') || $request->user()->can('inventory.manage'), 403);
        abort_if($device->revoked_at !== null, 410, 'Perangkat ini sudah dicabut aksesnya.');
        $providedToken = (string) $request->header('X-POS-Device-Token');
        abort_unless($providedToken !== '' && hash_equals($device->device_token_hash, hash('sha256', $providedToken)), 401, 'Kredensial perangkat tidak valid.');

        $data = $request->validate([
            'pending_transactions_count' => ['required', 'integer', 'min:0', 'max:100000'],
            'last_sync_at' => ['nullable', 'date'],
        ]);

        $device->forceFill([
            'pending_transactions_count' => $data['pending_transactions_count'],
            'last_pending_report_at' => now(),
            'last_seen_at' => now(),
            'last_sync_at' => $data['last_sync_at'] ?? $device->last_sync_at,
        ])->save();

        return response()->json([
            'device_id' => $device->uuid,
            'pending_transactions_count' => $device->pending_transactions_count,
            'reported_at' => $device->last_pending_report_at,
        ]);
    }

    public function monitoring(Request $request): JsonResponse
    {
        $this->authorizeManagement($request);

        $devices = PosDevice::query()->whereNull('revoked_at')
            ->with('registrant:id,name')
            ->orderByDesc('pending_transactions_count')
            ->orderByDesc('last_seen_at')
            ->get();

        return response()->json([
            'summary' => [
                'registered_devices' => PosDevice::query()->count(),
                'active_devices' => $devices->count(),
                'devices_with_pending' => $devices->where('pending_transactions_count', '>', 0)->count(),
                'pending_transactions_last_reported' => $devices->sum('pending_transactions_count'),
            ],
            'pending_counts_are_last_device_reports' => true,
            'data' => $devices,
        ]);
    }
}

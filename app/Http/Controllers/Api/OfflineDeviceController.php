<?php

namespace App\Http\Controllers\Api;

use App\Models\PosDevice;
use App\Models\OfflineStockAllocation;
use App\Models\OfflineGrant;
use App\Models\Event;
use App\Models\User;
use Illuminate\Support\Facades\DB;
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

        $data = $request->validate([
            'force_lost_device' => ['sometimes', 'accepted'],
            'confirm_pending_transactions_reconciled' => ['sometimes', 'required_if:force_lost_device,true', 'accepted'],
            'reason' => ['required_if:force_lost_device,true', 'string', 'min:10', 'max:1000'],
        ]);
        $reportIsStale = ! $device->last_pending_report_at || $device->last_pending_report_at->lt(now()->subMinutes(15));
        $hasPending = (int) $device->pending_transactions_count > 0;
        $forceLostDevice = (bool) ($data['force_lost_device'] ?? false);

        if (($hasPending || $reportIsStale) && ! $forceLostDevice) {
            return response()->json([
                'message' => 'Pencabutan normal ditolak: perangkat masih memiliki transaksi pending atau laporan terakhirnya sudah kedaluwarsa. Untuk perangkat hilang, gunakan konfirmasi admin dan alasan pencabutan.',
                'pending_transactions_count' => $device->pending_transactions_count,
                'last_pending_report_at' => $device->last_pending_report_at,
            ], 409);
        }

        DB::transaction(function () use ($device, $request, $data, $forceLostDevice): void {
            $device->forceFill([
                'revoked_at' => now(),
                'revoked_by' => $request->user()->id,
                'revocation_reason' => $forceLostDevice
                    ? $data['reason']
                    : 'Pencabutan normal setelah laporan pending terbaru menunjukkan nol transaksi.',
            ])->save();
            OfflineGrant::query()->where('pos_device_id', $device->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            // Keep remaining stock quota reserved until an administrator explicitly
            // reconciles the device. Revocation must never silently return stock.
        });

        return response()->json(['message' => 'Perangkat berhasil dicabut.', 'device' => $device]);
    }

    public function heartbeat(Request $request, PosDevice $device): JsonResponse
    {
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

    public function allocations(Request $request, PosDevice $device): JsonResponse
    {
        $this->authorizeManagement($request);

        return response()->json([
            'data' => OfflineStockAllocation::query()
                ->with(['location:id,name,type', 'product:id,sku,name'])
                ->where('pos_device_id', $device->id)
                ->orderByDesc('created_at')
                ->get(),
        ]);
    }

    public function allocate(Request $request, PosDevice $device): JsonResponse
    {
        $this->authorizeManagement($request);
        abort_if($device->revoked_at !== null, 410, 'Perangkat ini sudah dicabut aksesnya.');

        $data = $request->validate([
            'location_id' => ['required', 'integer', 'exists:locations,id'],
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'quantity' => ['required', 'integer', 'min:1'],
            'expires_at' => ['required', 'date', 'after:now'],
        ]);

        $allocation = DB::transaction(function () use ($data, $device, $request): OfflineStockAllocation {
            $location = DB::table('locations')->where('id', $data['location_id'])
                ->where('is_active', true)->lockForUpdate()->first();
            abort_unless($location, 422, 'Lokasi tidak aktif atau tidak ditemukan.');

            $product = DB::table('products')->where('id', $data['product_id'])
                ->where('is_active', true)->lockForUpdate()->first();
            abort_unless($product, 422, 'Produk tidak aktif atau tidak ditemukan.');

            $balance = DB::table('stock_balances')
                ->where('location_id', $location->id)
                ->where('product_id', $product->id)
                ->lockForUpdate()->first();
            abort_unless($balance, 422, 'Saldo stok produk belum tersedia di lokasi ini.');

            $allocated = (int) DB::table('offline_stock_allocations')
                ->where('location_id', $location->id)
                ->where('product_id', $product->id)
                ->where('status', 'active')
                ->selectRaw('COALESCE(SUM(allocated_quantity - consumed_quantity), 0) as remaining')
                ->value('remaining');

            $available = (int) $balance->quantity - (int) $balance->reserved_quantity - $allocated;
            if ((int) $data['quantity'] > $available) {
                abort(422, 'Kuota offline melebihi stok bebas. Stok bebas saat ini: '.max(0, $available).'.');
            }

            return OfflineStockAllocation::query()->create([
                'pos_device_id' => $device->id,
                'location_id' => $location->id,
                'product_id' => $product->id,
                'allocated_quantity' => $data['quantity'],
                'consumed_quantity' => 0,
                'status' => 'active',
                'expires_at' => $data['expires_at'],
                'created_by' => $request->user()->id,
            ]);
        });

        return response()->json($allocation->load(['location:id,name,type', 'product:id,sku,name']), 201);
    }


    public function issueGrant(Request $request, PosDevice $device): JsonResponse
    {
        $this->authorizeManagement($request);
        abort_if($device->revoked_at !== null, 410, 'Perangkat ini sudah dicabut aksesnya.');

        abort_if($device->pending_transactions_count > 0, 409, 'Perangkat masih memiliki transaksi offline yang belum tersinkronisasi.');
        $hasPreviousGrant = OfflineGrant::query()->where('pos_device_id', $device->id)->exists();
        abort_if($hasPreviousGrant && (! $device->last_pending_report_at || $device->last_pending_report_at->lt(now()->subMinutes(15))), 409, 'Perangkat harus mengirim heartbeat terbaru sebelum menerima grant baru.');

        $data = $request->validate([
            'confirm_no_pending_transactions' => ['required', 'accepted'],
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'location_id' => ['required', 'integer', 'exists:locations,id'],
            'event_id' => ['nullable', 'integer', 'exists:events,id'],
            'expires_at' => ['required', 'date', 'after:now'],
        ]);

        $expiresAt = \Illuminate\Support\Carbon::parse($data['expires_at'])->utc();
        $utcNow = now('UTC');
        abort_if($expiresAt->lessThanOrEqualTo($utcNow), 422, 'Waktu kedaluwarsa grant harus berada di masa depan.');
        abort_if($expiresAt->greaterThan($utcNow->copy()->addHours(12)), 422, 'Masa offline grant maksimal 12 jam.');

        $user = User::query()->findOrFail($data['user_id']);
        $location = DB::table('locations')->where('id', $data['location_id'])->where('is_active', true)->first();
        abort_unless($location, 422, 'Lokasi tidak aktif atau tidak ditemukan.');

        $event = null;
        if (! empty($data['event_id'])) {
            $event = Event::query()->whereKey($data['event_id'])->where('status', 'active')->first();
            abort_unless($event && (int) $event->location_id === (int) $location->id, 422, 'Event tidak aktif atau lokasi tidak sesuai.');
            abort_unless($user->can('pos.event') && DB::table('event_assignments')->where('event_id', $event->id)->where('user_id', $user->id)->exists(), 403, 'Kasir tidak ditugaskan pada event ini.');
        } else {
            abort_unless($location->type === 'main_store' && $user->can('pos.store'), 403, 'Kasir tidak memiliki akses POS toko utama.');
        }

        $allocations = OfflineStockAllocation::query()
            ->where('pos_device_id', $device->id)
            ->where('location_id', $location->id)
            ->where('status', 'active')
            ->where('expires_at', '>=', $expiresAt)
            ->whereRaw('allocated_quantity > consumed_quantity')
            ->get();

        abort_if($allocations->isEmpty(), 422, 'Belum ada kuota stok aktif yang mencakup masa berlaku grant ini.');
        abort_if(
            OfflineStockAllocation::query()->where('pos_device_id', $device->id)
                ->where('location_id', $location->id)->where('status', 'active')
                ->where('expires_at', '<', $expiresAt)->exists(),
            422,
            'Ada alokasi stok yang berakhir sebelum grant. Perpanjang atau sesuaikan alokasi terlebih dahulu.'
        );

        $token = Str::random(80);
        $grant = DB::transaction(function () use ($device, $user, $location, $event, $expiresAt, $token, $request): OfflineGrant {
            OfflineGrant::query()->where('pos_device_id', $device->id)
                ->whereNull('revoked_at')->update(['revoked_at' => now()]);

            return OfflineGrant::query()->create([
                'uuid' => (string) Str::uuid(),
                'pos_device_id' => $device->id,
                'user_id' => $user->id,
                'location_id' => $location->id,
                'event_id' => $event?->id,
                'token_hash' => hash('sha256', $token),
                'permissions' => ['checkout.cash', 'catalog.read', 'receipt.print'],
                'issued_at' => now('UTC'),
                'expires_at' => $expiresAt,
                'created_by' => $request->user()->id,
            ]);
        });

        return response()->json([
            'grant' => $grant->load(['user:id,name', 'location:id,name,type', 'event:id,name,event_code']),
            'grant_token' => $token,
            'offline_payment_methods' => ['cash'],
            'message' => 'Simpan grant token dengan aman pada perangkat ini. Token hanya ditampilkan sekali.',
        ], 201);
    }

    public function bootstrap(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_uuid' => ['required', 'uuid'],
            'grant_token' => ['required', 'string', 'min:40', 'max:120'],
        ]);

        $device = PosDevice::query()->where('uuid', $data['device_uuid'])->firstOrFail();
        abort_if($device->revoked_at !== null, 410, 'Perangkat ini sudah dicabut aksesnya.');
        $providedDeviceToken = (string) $request->header('X-POS-Device-Token');
        abort_unless($providedDeviceToken !== '' && hash_equals($device->device_token_hash, hash('sha256', $providedDeviceToken)), 401, 'Kredensial perangkat tidak valid.');

        $grant = OfflineGrant::query()
            ->where('pos_device_id', $device->id)
            ->where('token_hash', hash('sha256', $data['grant_token']))
            ->first();

        abort_unless($grant, 401, 'Offline grant tidak cocok dengan perangkat ini.');
        abort_if($grant->revoked_at !== null, 410, 'Offline grant sudah dicabut.');
        abort_if(\Illuminate\Support\Carbon::parse($grant->getRawOriginal('expires_at'), 'UTC')->lessThanOrEqualTo(now('UTC')), 410, 'Offline grant sudah kedaluwarsa.');
        abort_unless((int) $grant->user_id === (int) $request->user()->id, 403, 'Grant offline ini diterbitkan untuk akun kasir yang berbeda.');

        $grant->load(['user:id,name', 'location:id,name,type', 'event:id,name,event_code,location_id']);

        $allocations = OfflineStockAllocation::query()
            ->where('pos_device_id', $device->id)
            ->where('location_id', $grant->location_id)
            ->where('status', 'active')
            ->where('expires_at', '>', now())
            ->whereColumn('allocated_quantity', '>', 'consumed_quantity')
            ->with('product:id,category_id,sku,barcode,name,unit,selling_price,event_price,is_active')
            ->get();

        $catalog = $allocations->filter(fn ($allocation) => $allocation->product && $allocation->product->is_active)
            ->groupBy('product_id')->map(function ($rows): array {
                $product = $rows->first()->product;
                return [
                    'id' => $product->id,
                    'sku' => $product->sku,
                    'barcode' => $product->barcode,
                    'name' => $product->name,
                    'unit' => $product->unit,
                    'selling_price' => $product->selling_price,
                    'event_price' => $product->event_price,
                    'offline_quantity' => $rows->sum(fn ($row) => max(0, $row->allocated_quantity - $row->consumed_quantity)),
                ];
            })->values();

        return response()->json([
            'device' => ['uuid' => $device->uuid, 'name' => $device->name],
            'grant' => [
                'uuid' => $grant->uuid,
                'user' => $grant->user,
                'location' => $grant->location,
                'event' => $grant->event,
                'permissions' => $grant->permissions,
                'issued_at' => $grant->issued_at,
                'expires_at' => $grant->expires_at,
            ],
            'offline_payment_methods' => ['cash'],
            'catalog' => $catalog,
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function reconcileAllocations(Request $request, PosDevice $device): JsonResponse
    {
        $this->authorizeManagement($request);

        $data = $request->validate([
            'confirm_pending_transactions_reconciled' => ['required', 'accepted'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        $result = DB::transaction(function () use ($device, $request, $data): array {
            $lockedDevice = PosDevice::query()->whereKey($device->id)->lockForUpdate()->firstOrFail();
            abort_if($lockedDevice->pending_transactions_count > 0, 409, 'Perangkat masih melaporkan transaksi pending. Sinkronkan atau rekonsiliasi transaksi terlebih dahulu.');

            $allocations = OfflineStockAllocation::query()
                ->where('pos_device_id', $lockedDevice->id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->get();

            $releasedQuantity = $allocations->sum(fn ($allocation) => max(0, (int) $allocation->allocated_quantity - (int) $allocation->consumed_quantity));
            if ($allocations->isNotEmpty()) {
                OfflineStockAllocation::query()->whereIn('id', $allocations->pluck('id'))->update(['status' => 'released']);
            }

            DB::table('offline_allocation_reconciliations')->insert([
                'pos_device_id' => $lockedDevice->id,
                'performed_by' => $request->user()->id,
                'reason' => $data['reason'],
                'released_quantity' => $releasedQuantity,
                'reconciled_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return ['released_quantity' => $releasedQuantity, 'allocations_reconciled' => $allocations->count()];
        });

        return response()->json([
            'message' => 'Rekonsiliasi kuota offline berhasil dicatat. Sisa kuota yang tidak terpakai telah dikembalikan ke stok bebas.',
            ...$result,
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

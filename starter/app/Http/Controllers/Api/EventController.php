<?php

namespace App\Http\Controllers\Api;

use App\Models\Event;
use App\Models\EventAssignment;
use App\Models\Location;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use Illuminate\Support\Carbon;
use App\Support\SafeDelete;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class EventController
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('events.manage') || $request->user()->can('pos.event') || $request->user()->can('reports.view'), 403);
        $events = Event::query()->with(['location:id,code,name', 'manager:id,name'])
            ->withCount(['sales' => fn ($query) => $query->where('status', 'completed')])
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')->toString()))
            ->latest('starts_at')->paginate(min(max($request->integer('per_page', 15), 1), 100));
        return response()->json($events);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('events.manage'), 403);
        $data = $request->validate([
            'event_code' => ['required', 'string', 'max:50', 'alpha_dash', 'unique:events,event_code'],
            'name' => ['required', 'string', 'max:180'], 'venue' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'], 'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'], 'manager_id' => ['nullable', 'integer', 'exists:users,id'],
            'notes' => ['nullable', 'string'],
        ]);
        $event = DB::transaction(function () use ($data, $request): Event {
            $location = Location::query()->create([
                'code' => 'EVT-'.Str::upper(Str::random(10)), 'name' => 'Stok Event - '.$data['name'],
                'type' => 'event', 'address' => $data['address'] ?? $data['venue'] ?? null, 'is_active' => true,
            ]);
            $event = Event::query()->create([
                'location_id' => $location->id, 'event_code' => Str::upper($data['event_code']),
                'name' => $data['name'], 'venue' => $data['venue'] ?? null, 'starts_at' => $data['starts_at'],
                'ends_at' => $data['ends_at'], 'status' => 'prepared',
                'manager_id' => $data['manager_id'] ?? $request->user()->id, 'notes' => $data['notes'] ?? null,
            ]);
            $managerId = $data['manager_id'] ?? $request->user()->id;
            EventAssignment::query()->firstOrCreate(
                ['event_id' => $event->id, 'user_id' => $managerId],
                ['assignment_role' => 'manager', 'assigned_by' => $request->user()->id],
            );
            return $event;
        });
        return response()->json($event->load(['location', 'manager']), 201);
    }

    public function show(Request $request, Event $event): JsonResponse
    {
        abort_unless($request->user()->can('events.manage') || $request->user()->can('pos.event') || $request->user()->can('reports.view'), 403);
        return response()->json($event->load(['location.stockBalances.product', 'manager', 'salesPersonAssignments.user', 'closing.items.product', 'sales' => fn ($query) => $query->where('status', 'completed')->latest()->limit(20)]));
    }

    public function activate(Request $request, Event $event): JsonResponse
    {
        abort_unless($request->user()->can('events.manage'), 403);
        if ($event->status !== 'prepared') throw ValidationException::withMessages(['status' => 'Hanya event yang sudah disiapkan yang dapat diaktifkan.']);
        $hasStock = DB::table('stock_balances')->where('location_id', $event->location_id)->where('quantity', '>', 0)->exists();
        if (! $hasStock) throw ValidationException::withMessages(['stock' => 'Event belum memiliki stok. Transfer dan terima stok terlebih dahulu.']);
        $event->update(['status' => 'active']);
        return response()->json($event->fresh(['location']));
    }

    public function assign(Request $request, Event $event): JsonResponse
    {
        abort_unless($request->user()->can('events.manage'), 403);
        if (! in_array($event->status, ['prepared', 'active'], true)) {
            throw ValidationException::withMessages(['status' => 'Penugasan hanya dapat diubah sebelum event ditutup.']);
        }
        $data = $request->validate(['user_id' => ['required', 'integer', 'exists:users,id'], 'assignment_role' => ['required', 'in:manager,sales']]);
        $assignment = EventAssignment::query()->updateOrCreate(
            ['event_id' => $event->id, 'user_id' => $data['user_id']],
            ['assignment_role' => $data['assignment_role'], 'assigned_by' => $request->user()->id],
        );
        return response()->json($assignment->load('user'), 201);
    }

    public function update(Request $request, Event $event): JsonResponse
    {
        abort_unless($request->user()->can('events.manage'), 403);
        if (in_array($event->status, ['closed', 'completed'], true)) {
            throw ValidationException::withMessages(['status' => 'Event yang sudah ditutup tidak dapat diubah.']);
        }
        $data = $request->validate([
            'event_code' => ['sometimes', 'required', 'string', 'max:50', 'alpha_dash', Rule::unique('events', 'event_code')->ignore($event->id)],
            'name' => ['sometimes', 'required', 'string', 'max:180'], 'venue' => ['sometimes', 'nullable', 'string', 'max:255'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'], 'starts_at' => ['sometimes', 'required', 'date'],
            'ends_at' => ['sometimes', 'required', 'date'], 'manager_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);
        $starts = isset($data['starts_at']) ? Carbon::parse($data['starts_at']) : $event->starts_at;
        $ends = isset($data['ends_at']) ? Carbon::parse($data['ends_at']) : $event->ends_at;
        if ($ends->lte($starts)) {
            throw ValidationException::withMessages(['ends_at' => 'Waktu selesai harus setelah waktu mulai.']);
        }
        DB::transaction(function () use ($event, $data, $request): void {
            $fields = array_intersect_key($data, array_flip(['name', 'venue', 'starts_at', 'ends_at', 'manager_id', 'notes']));
            if (isset($data['event_code'])) $fields['event_code'] = Str::upper($data['event_code']);
            $event->update($fields);
            if (isset($data['name']) || array_key_exists('address', $data) || array_key_exists('venue', $data)) {
                $event->location()->update(array_filter([
                    'name' => isset($data['name']) ? 'Stok Event - '.$data['name'] : null,
                    'address' => $data['address'] ?? $data['venue'] ?? null,
                ], fn ($v) => $v !== null));
            }
            if (! empty($data['manager_id'])) {
                EventAssignment::query()->firstOrCreate(['event_id' => $event->id, 'user_id' => $data['manager_id']], ['assignment_role' => 'manager', 'assigned_by' => $request->user()->id]);
            }
            SafeDelete::audit($request, 'event.updated', Event::class, $event->id, ['changed' => array_keys($data)]);
        });
        return response()->json($event->refresh()->load(['location', 'manager']));
    }

    public function destroy(Request $request, Event $event): JsonResponse
    {
        abort_unless($request->user()->can('events.manage'), 403);
        if ($event->status !== 'prepared') {
            throw ValidationException::withMessages(['delete' => 'Hanya event yang masih disiapkan yang dapat dihapus. Event aktif atau selesai tetap disimpan sebagai riwayat.']);
        }
        SafeDelete::guard('Event', [
            'penjualan' => SafeDelete::count('sales', 'event_id', $event->id),
            'penutupan event' => SafeDelete::count('event_closings', 'event_id', $event->id),
            'transfer stok' => DB::table('stock_transfers')->where(fn ($q) => $q->where('from_location_id', $event->location_id)->orWhere('to_location_id', $event->location_id))->count(),
            'riwayat stok' => SafeDelete::count('stock_movements', 'location_id', $event->location_id),
            'biaya' => SafeDelete::count('expenses', 'event_id', $event->id),
        ]);
        DB::transaction(function () use ($event, $request): void {
            SafeDelete::audit($request, 'event.deleted', Event::class, $event->id, ['event_code' => $event->event_code, 'name' => $event->name]);
            $locationId = $event->location_id;
            DB::table('stock_balances')->where('location_id', $locationId)->delete();
            $event->delete();
            DB::table('locations')->where('id', $locationId)->delete();
        });
        return response()->json(['message' => 'Event dihapus.']);
    }
}

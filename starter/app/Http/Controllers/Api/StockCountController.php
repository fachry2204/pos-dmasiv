<?php

namespace App\Http\Controllers\Api;

use App\Models\StockCount;
use App\Services\StockCountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class StockCountController
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('inventory.manage'), 403);
        return response()->json(StockCount::query()->with(['location:id,name', 'creator:id,name'])->withCount('items')
            ->when($request->filled('location_id'), fn ($q) => $q->where('location_id', $request->integer('location_id')))
            ->latest('id')->paginate(30));
    }

    public function store(Request $request, StockCountService $service): JsonResponse
    {
        abort_unless($request->user()->can('inventory.manage'), 403);
        $data = $request->validate(['location_id' => ['required', 'integer', 'exists:locations,id'], 'notes' => ['nullable', 'string', 'max:500']]);
        return response()->json($service->start($data['location_id'], $data['notes'] ?? null, $request->user()->id), 201);
    }

    public function show(Request $request, StockCount $stockCount): JsonResponse
    {
        abort_unless($request->user()->can('inventory.manage'), 403);
        return response()->json($stockCount->load(['items.product:id,sku,barcode,name,unit', 'location:id,name']));
    }

    public function record(Request $request, StockCount $stockCount, StockCountService $service): JsonResponse
    {
        abort_unless($request->user()->can('inventory.manage'), 403);
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'distinct'],
            'items.*.counted_quantity' => ['nullable', 'integer', 'min:0'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
        ]);
        return response()->json($service->record($stockCount, $data['items']));
    }

    public function finalize(Request $request, StockCount $stockCount, StockCountService $service): JsonResponse
    {
        abort_unless($request->user()->can('inventory.manage'), 403);
        return response()->json($service->finalize($stockCount, $request->user()->id));
    }

    public function cancel(Request $request, StockCount $stockCount, StockCountService $service): JsonResponse
    {
        abort_unless($request->user()->can('inventory.manage'), 403);
        return response()->json($service->cancel($stockCount, $request->user()->id));
    }
}

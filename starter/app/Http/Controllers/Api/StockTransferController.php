<?php

namespace App\Http\Controllers\Api;

use App\Models\Product;
use App\Models\StockTransfer;
use App\Services\StockTransferService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class StockTransferController
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('inventory.view'), 403);
        $transfers = StockTransfer::query()->with(['fromLocation:id,name,type', 'toLocation:id,name,type', 'items.product:id,sku,name,unit'])
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')->toString()))
            ->latest('id')->paginate(min(max($request->integer('per_page', 15), 1), 100));
        return response()->json($transfers);
    }

    public function store(Request $request, StockTransferService $service): JsonResponse
    {
        abort_unless($request->user()->can('transfers.manage'), 403);
        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'max:100'],
            'from_location_id' => ['required', 'integer', 'exists:locations,id'],
            'to_location_id' => ['required', 'integer', 'different:from_location_id', 'exists:locations,id'],
            'notes' => ['nullable', 'string'], 'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'distinct', Product::sellableExists()],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
        ]);
        $transfer = $service->createAndDispatch($data, $request->user()->id);
        return response()->json($transfer, $transfer->wasRecentlyCreated ? 201 : 200);
    }

    public function receive(Request $request, StockTransfer $transfer, StockTransferService $service): JsonResponse
    {
        abort_unless($request->user()->can('transfers.manage'), 403);
        return response()->json($service->receiveAll($transfer, $request->user()->id));
    }
}

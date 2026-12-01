<?php

namespace App\Http\Controllers\Api;

use App\Models\Product;
use App\Models\StockMovement;
use App\Services\StockAdjustmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class StockAdjustmentController
{
    public function store(Request $request, StockAdjustmentService $service): JsonResponse
    {
        abort_unless($request->user()->can('inventory.manage'), 403);
        $data = $request->validate([
            'product_id' => ['required', 'integer', Product::sellableExists()],
            'location_id' => ['required', 'integer', 'exists:locations,id'],
            'direction' => ['required', 'in:in,out'], 'quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'movement_type' => ['required', 'in:opening_balance,purchase_in,adjustment_in,adjustment_out,damaged_out,loss_out'],
            'notes' => ['required', 'string', 'max:1000'],
        ]);
        if ($data['direction'] === 'out' && ! in_array($data['movement_type'], ['adjustment_out', 'damaged_out', 'loss_out'], true)) {
            return response()->json(['message' => 'Tipe mutasi keluar tidak sesuai dengan arah penyesuaian.'], 422);
        }
        if ($data['direction'] === 'in' && in_array($data['movement_type'], ['adjustment_out', 'damaged_out', 'loss_out'], true)) {
            return response()->json(['message' => 'Tipe mutasi keluar tidak dapat digunakan untuk stok masuk.'], 422);
        }
        return response()->json($service->adjust($data, $request->user()->id), 201);
    }

    public function movements(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('inventory.view'), 403);
        $movements = StockMovement::query()->with(['product:id,sku,name,unit', 'location:id,name,type'])
            ->when($request->filled('product_id'), fn ($query) => $query->where('product_id', $request->integer('product_id')))
            ->when($request->filled('location_id'), fn ($query) => $query->where('location_id', $request->integer('location_id')))
            ->latest('created_at')->paginate(min(max($request->integer('per_page', 30), 1), 100));
        return response()->json($movements);
    }
}

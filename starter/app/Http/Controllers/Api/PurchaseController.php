<?php

namespace App\Http\Controllers\Api;

use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Services\PurchaseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PurchaseController
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('purchases.manage'), 403);
        return response()->json(Purchase::query()->with(['supplier:id,code,name', 'location:id,name', 'creator:id,name'])->withCount('items')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->when($request->filled('supplier_id'), fn ($q) => $q->where('supplier_id', $request->integer('supplier_id')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('purchase_date', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('purchase_date', '<=', $request->date('to')))
            ->latest('purchase_date')->latest('id')->paginate(min(max($request->integer('per_page', 30), 1), 100)));
    }

    public function show(Request $request, Purchase $purchase): JsonResponse
    {
        abort_unless($request->user()->can('purchases.manage'), 403);
        return response()->json($purchase->load(['items.product:id,sku,name,unit,cost_price', 'supplier', 'location', 'creator:id,name', 'receiver:id,name']));
    }

    public function store(Request $request, PurchaseService $service): JsonResponse
    {
        abort_unless($request->user()->can('purchases.manage'), 403);
        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'max:100'],
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'location_id' => ['required', 'integer', 'exists:locations,id'],
            'supplier_invoice_number' => ['nullable', 'string', 'max:80'],
            'purchase_date' => ['required', 'date', 'before_or_equal:today'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'], 'notes' => ['nullable', 'string'],
            'receive_now' => ['sometimes', 'boolean'], 'update_cost_price' => ['sometimes', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0'],
        ]);
        $purchase = $service->create($data, $request->user()->id);
        return response()->json($purchase, $purchase->wasRecentlyCreated ? 201 : 200);
    }

    public function receive(Request $request, Purchase $purchase, PurchaseService $service): JsonResponse
    {
        abort_unless($request->user()->can('purchases.manage'), 403);
        $data = $request->validate(['update_cost_price' => ['sometimes', 'boolean']]);
        return response()->json($service->receive($purchase, $request->user()->id, $data['update_cost_price'] ?? true));
    }

    public function cancel(Request $request, Purchase $purchase, PurchaseService $service): JsonResponse
    {
        abort_unless($request->user()->can('purchases.manage'), 403);
        return response()->json($service->cancel($purchase, $request->user()->id));
    }

    /** Purchase price history per supplier for one product (received purchases only). */
    public function productPriceHistory(Request $request, int $product): JsonResponse
    {
        abort_unless($request->user()->can('purchases.manage') || $request->user()->can('reports.view'), 403);
        $rows = PurchaseItem::query()->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->leftJoin('suppliers', 'suppliers.id', '=', 'purchases.supplier_id')
            ->where('purchase_items.product_id', $product)->where('purchases.status', 'received')
            ->orderByDesc('purchases.purchase_date')->orderByDesc('purchases.id')->limit(100)
            ->get([
                'purchases.id as purchase_id', 'purchases.purchase_number', 'purchases.purchase_date', 'purchases.supplier_invoice_number',
                'suppliers.id as supplier_id', 'suppliers.name as supplier_name',
                'purchase_items.quantity', 'purchase_items.unit_cost',
            ]);
        $bySupplier = $rows->groupBy('supplier_id')->map(fn ($group) => [
            'supplier_id' => $group->first()->supplier_id, 'supplier_name' => $group->first()->supplier_name,
            'total_quantity' => (int) $group->sum('quantity'),
            'average_unit_cost' => round($group->sum(fn ($r) => $r->quantity * (float) $r->unit_cost) / max(1, $group->sum('quantity')), 2),
            'last_unit_cost' => (float) $group->first()->unit_cost, 'last_purchase_date' => $group->first()->purchase_date,
        ])->values();
        return response()->json(['by_supplier' => $bySupplier, 'history' => $rows]);
    }
}

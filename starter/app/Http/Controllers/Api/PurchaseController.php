<?php

namespace App\Http\Controllers\Api;

use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Services\PurchaseService;
use App\Services\SupplierPaymentService;
use App\Models\PurchasePayment;
use Illuminate\Support\Facades\DB;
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
            'due_date' => ['nullable', 'date', 'after_or_equal:purchase_date'],
            'discount_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999999'], 'notes' => ['nullable', 'string'],
            'receive_now' => ['sometimes', 'boolean'], 'update_cost_price' => ['sometimes', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'distinct', Product::sellableExists()],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0', 'max:999999999999'],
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

    public function pay(Request $request, Purchase $purchase, SupplierPaymentService $service): JsonResponse
    {
        abort_unless($request->user()->can('purchases.manage'), 403);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'method' => ['required', 'in:cash,transfer,debit,credit,qris,other'],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'paid_at' => ['nullable', 'date', 'before_or_equal:now'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $payment = $service->pay($purchase, $data, $request->user()->id);
        return response()->json($payment->load('creator:id,name'), 201);
    }

    /** Open supplier invoices (received, not fully paid) with totals per supplier. */
    public function payables(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('purchases.manage'), 403);
        $invoices = Purchase::query()->with(['supplier:id,code,name'])
            ->where('status', 'received')->whereRaw('paid_amount + returned_amount < grand_total')
            ->when($request->filled('supplier_id'), fn ($q) => $q->where('supplier_id', $request->integer('supplier_id')))
            ->orderByRaw('CASE WHEN due_date IS NULL THEN 1 ELSE 0 END')->orderBy('due_date')->orderBy('id')
            ->get()
            ->map(fn (Purchase $p) => [
                'id' => $p->id, 'purchase_number' => $p->purchase_number, 'supplier_id' => $p->supplier_id,
                'supplier_name' => $p->supplier?->name, 'supplier_invoice_number' => $p->supplier_invoice_number,
                'purchase_date' => $p->purchase_date, 'due_date' => $p->due_date,
                'grand_total' => (float) $p->grand_total, 'paid_amount' => (float) $p->paid_amount, 'returned_amount' => (float) $p->returned_amount,
                'outstanding' => round((float) $p->grand_total - (float) $p->paid_amount - (float) $p->returned_amount, 2),
                'overdue' => $p->due_date !== null && $p->due_date->lt(now()->startOfDay()),
            ]);
        $bySupplier = $invoices->groupBy('supplier_id')->map(fn ($rows) => [
            'supplier_id' => $rows->first()['supplier_id'], 'supplier_name' => $rows->first()['supplier_name'],
            'invoices' => $rows->count(), 'outstanding' => round($rows->sum('outstanding'), 2),
            'overdue' => round($rows->where('overdue', true)->sum('outstanding'), 2),
        ])->sortByDesc('outstanding')->values();
        return response()->json([
            'total_outstanding' => round($invoices->sum('outstanding'), 2),
            'total_overdue' => round($invoices->where('overdue', true)->sum('outstanding'), 2),
            'by_supplier' => $bySupplier, 'invoices' => $invoices->values(),
        ]);
    }

    public function returnItems(Request $request, Purchase $purchase, \App\Services\PurchaseReturnService $service): JsonResponse
    {
        abort_unless($request->user()->can('purchases.manage'), 403);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.purchase_item_id' => ['required', 'integer', 'distinct', 'exists:purchase_items,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
        ]);
        return response()->json($service->return($purchase, $data['items'], trim($data['reason']), $request->user()->id), 201);
    }
}

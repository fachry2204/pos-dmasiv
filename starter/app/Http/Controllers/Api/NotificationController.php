<?php

namespace App\Http\Controllers\Api;

use App\Models\Purchase;
use App\Models\StockCount;
use App\Models\StockBalance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Things that need attention, limited to what the signed-in user may see. */
final class NotificationController
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        $sections = [];

        if ($user->can('inventory.view')) {
            $low = StockBalance::query()->join('products', 'products.id', '=', 'stock_balances.product_id')
                ->join('locations', 'locations.id', '=', 'stock_balances.location_id')
                ->where('products.is_active', true)->where('locations.is_active', true)
                ->whereRaw('(stock_balances.quantity - stock_balances.reserved_quantity) <= products.low_stock_threshold');
            $sections['low_stock'] = [
                'count' => (clone $low)->count(),
                'items' => (clone $low)->orderByRaw('(stock_balances.quantity - stock_balances.reserved_quantity) ASC')->limit(10)
                    ->get(['products.name as product_name', 'products.sku', 'locations.name as location_name',
                        'stock_balances.quantity', 'stock_balances.reserved_quantity', 'products.low_stock_threshold']),
            ];
        }

        if ($user->can('purchases.manage')) {
            $overdue = Purchase::query()->where('status', 'received')
                ->whereRaw('paid_amount + returned_amount < grand_total')
                ->whereNotNull('due_date')->whereDate('due_date', '<', now()->toDateString())
                ->with('supplier:id,name')->orderBy('due_date')->get(['id', 'purchase_number', 'supplier_id', 'due_date', 'grand_total', 'paid_amount', 'returned_amount']);
            $sections['overdue_payables'] = [
                'count' => $overdue->count(),
                'total' => round($overdue->sum(fn ($p) => (float) $p->grand_total - (float) $p->paid_amount - (float) $p->returned_amount), 2),
                'items' => $overdue->take(10)->map(fn ($p) => [
                    'id' => $p->id, 'purchase_number' => $p->purchase_number, 'supplier_name' => $p->supplier?->name,
                    'due_date' => $p->due_date?->toDateString(),
                    'outstanding' => round((float) $p->grand_total - (float) $p->paid_amount - (float) $p->returned_amount, 2),
                ])->values(),
            ];
        }

        if ($user->can('inventory.manage')) {
            $open = StockCount::query()->where('status', 'draft')->with('location:id,name')->get(['id', 'count_number', 'location_id', 'created_at']);
            $sections['open_stock_counts'] = [
                'count' => $open->count(),
                'items' => $open->map(fn ($c) => ['id' => $c->id, 'count_number' => $c->count_number, 'location_name' => $c->location?->name, 'started_at' => $c->created_at?->toISOString()])->values(),
            ];
        }

        $total = collect($sections)->sum('count');
        return response()->json(['total' => $total, 'sections' => $sections]);
    }
}

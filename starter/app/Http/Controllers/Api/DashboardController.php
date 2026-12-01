<?php

namespace App\Http\Controllers\Api;

use App\Models\Customer;
use App\Models\Event;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockBalance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class DashboardController
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('dashboard.view'), 403);
        $range = $request->string('range', 'today')->toString();
        $from = match ($range) {
            'week' => now()->subDays(6)->startOfDay(),
            'month' => now()->startOfMonth(),
            default => now()->startOfDay(),
        };
        $to = now()->endOfDay();
        $salesQuery = Sale::query()->whereIn('status', ['completed', 'refunded'])->whereBetween('completed_at', [$from, $to]);
        $sales = (clone $salesQuery)->selectRaw('COALESCE(SUM(grand_total - refunded_amount), 0) as revenue, COUNT(*) as transactions')->first();
        $lowStock = StockBalance::query()->join('products', 'products.id', '=', 'stock_balances.product_id')
            ->where('products.is_active', true)
            ->whereRaw('(stock_balances.quantity - stock_balances.reserved_quantity) <= products.low_stock_threshold')
            ->distinct('stock_balances.product_id')->count('stock_balances.product_id');
        $recentSales = Sale::query()->with(['customer:id,name', 'event:id,name', 'cashier:id,name'])
            ->where('status', 'completed')->latest('completed_at')->limit(8)->get([
                'id', 'sale_number', 'channel', 'event_id', 'customer_id', 'cashier_id', 'grand_total', 'completed_at',
            ]);
        $dailySales = Sale::query()->whereIn('status', ['completed', 'refunded'])->whereBetween('completed_at', [$from, $to])
            ->selectRaw('DATE(completed_at) as day, SUM(grand_total - refunded_amount) as total')
            ->groupBy(DB::raw('DATE(completed_at)'))->orderBy('day')->get();
        return response()->json([
            'range' => $range, 'period' => ['from' => $from->toISOString(), 'to' => $to->toISOString()],
            'stats' => [
                'revenue' => (float) ($sales->revenue ?? 0), 'transactions' => (int) ($sales->transactions ?? 0),
                'active_products' => Product::query()->sellable()->where('is_active', true)->count(),
                'active_events' => Event::query()->where('status', 'active')->count(),
                'customers' => Customer::query()->where('is_active', true)->count(),
                'members' => Customer::query()->where('is_active', true)->where('is_member', true)->count(),
                'low_stock_products' => $lowStock,
            ],
            'recent_sales' => $recentSales, 'daily_sales' => $dailySales,
        ]);
    }
}

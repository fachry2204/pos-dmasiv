<?php

namespace App\Http\Controllers\Api;

use App\Models\Purchase;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Sales statistics and plain-language insights for the dashboard. Every money
 * figure is net of refunds; voided sales are ignored. Each period is compared
 * with the period of the same length right before it.
 */
final class DashboardInsightController
{
    private const NET_QTY = '(sale_items.quantity - sale_items.refunded_quantity)';
    private const NET_LINE = 'sale_items.line_total * (sale_items.quantity - sale_items.refunded_quantity) / sale_items.quantity';

    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->can('dashboard.view'), 403);
        $range = in_array($request->query('range'), ['today', 'week', 'month'], true) ? $request->query('range') : 'month';
        $to = now();
        $from = match ($range) {
            'today' => now()->startOfDay(),
            'week' => now()->subDays(6)->startOfDay(),
            default => now()->startOfMonth(),
        };
        $prevTo = $from->copy()->subSecond();
        $prevFrom = $prevTo->copy()->subSeconds($from->diffInSeconds($to));
        $canSeeProfit = $user->can('reports.view');

        $current = $this->summary($from, $to, $canSeeProfit);
        $previous = $this->summary($prevFrom, $prevTo, $canSeeProfit);
        $channels = $this->channels($from, $to);
        $prevChannels = $this->channels($prevFrom, $prevTo);
        $topProducts = $this->topProducts($from, $to, $canSeeProfit);
        $events = $this->events($from, $to);

        return response()->json([
            'range' => $range,
            'period' => ['from' => $from->toISOString(), 'to' => $to->toISOString()],
            'previous_period' => ['from' => $prevFrom->toISOString(), 'to' => $prevTo->toISOString()],
            'summary' => [
                ...$current,
                'revenue_change' => $this->change($current['revenue'], $previous['revenue']),
                'transactions_change' => $this->change($current['transactions'], $previous['transactions']),
                'average_change' => $this->change($current['average'], $previous['average']),
                'days' => max(1, (int) ceil($from->diffInDays($to) ?: 1)),
            ],
            'channels' => $channels,
            'payments' => $this->payments($from, $to),
            'top_products' => $topProducts,
            'categories' => $this->categories($from, $to),
            'members' => $this->members($from, $to),
            'events' => $events,
            'insights' => $this->insights($user, $current, $previous, $channels, $prevChannels, $topProducts, $events, $from, $to),
        ]);
    }

    private function sales(Carbon $from, Carbon $to): Builder
    {
        return DB::table('sales')->whereIn('sales.status', ['completed', 'refunded'])->whereBetween('sales.completed_at', [$from, $to]);
    }

    private function summary(Carbon $from, Carbon $to, bool $withProfit): array
    {
        $row = $this->sales($from, $to)->selectRaw('COALESCE(SUM(grand_total - refunded_amount), 0) as revenue, COUNT(*) as transactions')->first();
        $revenue = round((float) $row->revenue, 2);
        $transactions = (int) $row->transactions;
        $profit = null;
        $margin = null;
        if ($withProfit) {
            $items = $this->sales($from, $to)->join('sale_items', 'sale_items.sale_id', '=', 'sales.id')
                ->selectRaw('COALESCE(SUM('.self::NET_LINE.'), 0) as net, COALESCE(SUM(sale_items.unit_cost_snapshot * '.self::NET_QTY.'), 0) as cost')->first();
            $profit = round((float) $items->net - (float) $items->cost, 2);
            $margin = (float) $items->net > 0 ? round($profit / (float) $items->net * 100, 1) : 0.0;
        }
        return [
            'revenue' => $revenue, 'transactions' => $transactions,
            'average' => $transactions > 0 ? round($revenue / $transactions, 2) : 0.0,
            'gross_profit' => $profit, 'margin_percent' => $margin,
        ];
    }

    private function change(float|int $now, float|int $before): ?float
    {
        if ((float) $before == 0.0) return null;
        return round(((float) $now - (float) $before) / (float) $before * 100, 1);
    }

    private function channels(Carbon $from, Carbon $to): array
    {
        $rows = $this->sales($from, $to)->selectRaw('channel, COALESCE(SUM(grand_total - refunded_amount), 0) as total')->groupBy('channel')->pluck('total', 'channel');
        $store = round((float) ($rows['store'] ?? 0), 2);
        $event = round((float) ($rows['event'] ?? 0), 2);
        $sum = $store + $event;
        return [
            'store' => ['amount' => $store, 'share' => $sum > 0 ? round($store / $sum * 100, 1) : 0.0],
            'event' => ['amount' => $event, 'share' => $sum > 0 ? round($event / $sum * 100, 1) : 0.0],
        ];
    }

    private function payments(Carbon $from, Carbon $to): array
    {
        // Cash includes the change handed back; refunds shrink every method in proportion.
        $rows = $this->sales($from, $to)->join('payments', 'payments.sale_id', '=', 'sales.id')
            ->selectRaw("payments.method as method, COALESCE(SUM((payments.amount - CASE WHEN payments.method = 'cash' THEN sales.change_amount ELSE 0 END) * (1 - sales.refunded_amount / NULLIF(sales.grand_total, 0))), 0) as total")
            ->groupBy('payments.method')->get();
        $sum = (float) $rows->sum('total');
        return $rows->map(fn ($r) => [
            'method' => $r->method, 'amount' => round(max(0, (float) $r->total), 2),
            'share' => $sum > 0 ? round(max(0, (float) $r->total) / $sum * 100, 1) : 0.0,
        ])->sortByDesc('amount')->values()->all();
    }

    private function topProducts(Carbon $from, Carbon $to, bool $withProfit): array
    {
        $rows = $this->sales($from, $to)->join('sale_items', 'sale_items.sale_id', '=', 'sales.id')
            ->selectRaw('sale_items.product_id as id, MAX(sale_items.product_name_snapshot) as name, SUM('.self::NET_QTY.') as quantity, SUM('.self::NET_LINE.') as revenue, SUM(sale_items.unit_cost_snapshot * '.self::NET_QTY.') as cost')
            ->groupBy('sale_items.product_id')->orderByDesc('revenue')->limit(5)->get();
        return $rows->map(fn ($r) => [
            'product_id' => (int) $r->id, 'name' => $r->name, 'quantity' => (int) $r->quantity,
            'revenue' => round((float) $r->revenue, 2),
            'margin_percent' => $withProfit && (float) $r->revenue > 0 ? round(((float) $r->revenue - (float) $r->cost) / (float) $r->revenue * 100, 1) : null,
        ])->all();
    }

    private function categories(Carbon $from, Carbon $to): array
    {
        $rows = $this->sales($from, $to)->join('sale_items', 'sale_items.sale_id', '=', 'sales.id')
            ->leftJoin('products', 'products.id', '=', 'sale_items.product_id')
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->selectRaw("COALESCE(MAX(categories.name), 'Tanpa kategori') as name, SUM(".self::NET_LINE.') as revenue')
            ->groupBy('products.category_id')->orderByDesc('revenue')->get();
        $sum = (float) $rows->sum('revenue');
        return $rows->map(fn ($r) => [
            'name' => $r->name, 'revenue' => round((float) $r->revenue, 2),
            'share' => $sum > 0 ? round((float) $r->revenue / $sum * 100, 1) : 0.0,
        ])->all();
    }

    private function members(Carbon $from, Carbon $to): array
    {
        $row = $this->sales($from, $to)->selectRaw(
            'COALESCE(SUM(CASE WHEN membership_tier_id IS NOT NULL THEN grand_total - refunded_amount ELSE 0 END), 0) as member, '.
            'COALESCE(SUM(CASE WHEN membership_tier_id IS NULL THEN grand_total - refunded_amount ELSE 0 END), 0) as other, '.
            'COALESCE(SUM(points_earned), 0) as points'
        )->first();
        $member = round((float) $row->member, 2);
        $other = round((float) $row->other, 2);
        $sum = $member + $other;
        return [
            'member_revenue' => $member, 'other_revenue' => $other,
            'member_share' => $sum > 0 ? round($member / $sum * 100, 1) : 0.0,
            'new_members' => DB::table('customers')->where('is_member', true)->whereBetween('joined_at', [$from->toDateString(), $to->toDateString()])->count(),
            'points_given' => (int) $row->points,
        ];
    }

    /** Events ranked by net sales in the period. */
    private function events(Carbon $from, Carbon $to): array
    {
        $rows = $this->sales($from, $to)->whereNotNull('sales.event_id')
            ->join('events', 'events.id', '=', 'sales.event_id')
            ->selectRaw('sales.event_id as id, MAX(events.name) as name, MAX(events.event_code) as code, MAX(events.status) as status, '.
                'COALESCE(SUM(sales.grand_total - sales.refunded_amount), 0) as revenue, COUNT(*) as transactions')
            ->groupBy('sales.event_id')->orderByDesc('revenue')->limit(8)->get();
        return $rows->map(fn ($r) => [
            'event_id' => (int) $r->id, 'name' => $r->name, 'code' => $r->code, 'status' => $r->status,
            'revenue' => round((float) $r->revenue, 2), 'transactions' => (int) $r->transactions,
        ])->all();
    }

    private function insights($user, array $current, array $previous, array $channels, array $prevChannels, array $topProducts, array $events, Carbon $from, Carbon $to): array
    {
        $money = fn (float $v) => 'Rp '.number_format($v, 0, ',', '.');
        $list = [];

        $change = $this->change($current['revenue'], $previous['revenue']);
        if ($current['transactions'] === 0) {
            $list[] = ['type' => 'trend', 'title' => 'Belum ada penjualan di periode ini', 'text' => 'Insight akan muncul setelah ada transaksi.'];
        } elseif ($change === null) {
            $list[] = ['type' => 'trend', 'title' => 'Omzet '.$money($current['revenue']), 'text' => 'Belum ada data periode sebelumnya untuk dibandingkan.'];
        } else {
            $growth = [];
            foreach (['store' => 'toko', 'event' => 'event'] as $key => $label) {
                $c = $this->change($channels[$key]['amount'], $prevChannels[$key]['amount']);
                if ($c !== null) $growth[$label] = $c;
            }
            arsort($growth);
            $detail = $growth ? 'Perubahan terbesar dari kanal '.array_key_first($growth).' ('.($growth[array_key_first($growth)] >= 0 ? '+' : '').str_replace('.', ',', (string) $growth[array_key_first($growth)]).'%).' : 'Dibanding periode sebelumnya yang sama panjangnya.';
            $list[] = ['type' => 'trend', 'title' => 'Omzet '.($change >= 0 ? 'naik ' : 'turun ').str_replace('.', ',', (string) abs($change)).'% dari periode lalu', 'text' => $detail];
        }

        if ($topProducts && $current['revenue'] > 0) {
            $top = $topProducts[0];
            $share = round($top['revenue'] / max(1, array_sum(array_column($topProducts, 'revenue'))) * 100);
            $stock = (int) DB::table('stock_balances')->where('product_id', $top['product_id'])->sum('quantity');
            $days = max(1, (int) ceil($from->diffInDays($to) ?: 1));
            $perDay = $top['quantity'] / $days;
            $cover = $perDay > 0 ? (int) floor($stock / $perDay) : null;
            $list[] = ['type' => 'product', 'title' => $top['name'].' produk terlaris ('.$share.'% dari 5 teratas)',
                'text' => 'Stok tersisa '.$stock.' unit'.($cover !== null ? ', cukup ±'.$cover.' hari pada laju jual sekarang.' : '.')];
        }

        if ($events) {
            $top = $events[0];
            $list[] = ['type' => 'event', 'title' => 'Event teramai: '.$top['name'],
                'text' => 'Total penjualan '.$money($top['revenue']).' dari '.$top['transactions'].' transaksi.'];
        } else {
            $list[] = ['type' => 'event', 'title' => 'Belum ada penjualan event', 'text' => 'Penjualan di event akan muncul di sini.'];
        }

        $actions = [];
        if ($user->can('inventory.view')) {
            $low = DB::table('stock_balances')->join('products', 'products.id', '=', 'stock_balances.product_id')
                ->join('locations', 'locations.id', '=', 'stock_balances.location_id')
                ->where('products.is_active', true)->where('locations.is_active', true)
                ->whereRaw('(stock_balances.quantity - stock_balances.reserved_quantity) <= products.low_stock_threshold')
                ->distinct()->count('stock_balances.product_id');
            if ($low) $actions[] = $low.' produk stok menipis';
        }
        if ($user->can('purchases.manage')) {
            $overdue = Purchase::query()->where('status', 'received')->whereRaw('paid_amount + returned_amount < grand_total')
                ->whereNotNull('due_date')->whereDate('due_date', '<', now()->toDateString())->get(['grand_total', 'paid_amount', 'returned_amount']);
            if ($overdue->count()) {
                $actions[] = $overdue->count().' faktur supplier lewat jatuh tempo ('.$money($overdue->sum(fn ($p) => (float) $p->grand_total - (float) $p->paid_amount - (float) $p->returned_amount)).')';
            }
        }
        $list[] = $actions
            ? ['type' => 'action', 'title' => 'Perlu tindakan', 'text' => ucfirst(implode(' dan ', $actions)).'.']
            : ['type' => 'action', 'title' => 'Tidak ada yang mendesak', 'text' => 'Stok aman dan tidak ada tagihan yang lewat jatuh tempo.'];

        return $list;
    }
}

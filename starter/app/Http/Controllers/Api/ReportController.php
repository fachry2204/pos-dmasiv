<?php

namespace App\Http\Controllers\Api;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Gross profit report. Revenue is the net line total (after member and promo
 * discounts); cost uses the unit cost snapshot stored at the moment of sale,
 * so later changes to a product's cost price never rewrite past profit.
 */
final class ReportController
{
    /*
     * Units and money that are still ours after partial refunds. Refunded units
     * leave revenue, discount and cost together; a fully refunded line counts zero.
     */
    private const NET_QTY = '(sale_items.quantity - sale_items.refunded_quantity)';
    private const NET_LINE = 'sale_items.line_total * (sale_items.quantity - sale_items.refunded_quantity) / sale_items.quantity';
    private const NET_DISCOUNT = 'sale_items.discount_amount * (sale_items.quantity - sale_items.refunded_quantity) / sale_items.quantity';

    private const GROUPS = ['product', 'product_group', 'event', 'sales_person', 'day', 'category'];

    public function profit(Request $request): JsonResponse|StreamedResponse
    {
        abort_unless($request->user()->can('reports.view'), 403);
        $filters = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'],
            'channel' => ['nullable', 'in:store,event'], 'event_id' => ['nullable', 'integer', 'exists:events,id'],
            'group_by' => ['nullable', 'in:'.implode(',', self::GROUPS)], 'format' => ['nullable', 'in:json,csv'],
        ]);
        $from = isset($filters['from']) ? Carbon::parse($filters['from'])->startOfDay() : now()->startOfMonth();
        $to = isset($filters['to']) ? Carbon::parse($filters['to'])->endOfDay() : now()->endOfDay();
        $groupBy = $filters['group_by'] ?? 'product';

        $rows = $this->grouped($this->itemsQuery($filters, $from, $to), $groupBy)->get()
            ->map(fn ($row) => $this->withProfit((array) $row))->values();
        if ($groupBy === 'event') {
            $expensesByEvent = $this->expensesQuery($filters, $from, $to)->selectRaw('event_id, SUM(amount) as total')
                ->groupBy('event_id')->pluck('total', 'event_id');
            $rows = $rows->map(function (array $row) use ($expensesByEvent): array {
                $expenses = round((float) ($expensesByEvent[$row['id']] ?? 0), 2);
                return [...$row, 'operating_expenses' => $expenses, 'net_profit' => round($row['gross_profit'] - $expenses, 2)];
            })->values();
        }

        if (($filters['format'] ?? 'json') === 'csv') {
            return $this->csv($rows->all(), $groupBy, $from, $to);
        }

        $totals = (array) $this->itemsQuery($filters, $from, $to)->selectRaw(
            'COALESCE(SUM('.self::NET_QTY.'), 0) as quantity, COALESCE(SUM('.self::NET_LINE.'), 0) as revenue, '.
            'COALESCE(SUM(sale_items.unit_cost_snapshot * '.self::NET_QTY.'), 0) as cost, '.
            'COALESCE(SUM('.self::NET_DISCOUNT.'), 0) as discount, COUNT(DISTINCT sales.id) as transactions'
        )->first();
        $voided = (array) $this->salesQuery($filters, $from, $to, 'void')
            ->selectRaw('COUNT(*) as count, COALESCE(SUM(grand_total), 0) as amount')->first();
        $tax = $this->salesQuery($filters, $from, $to, ['completed', 'refunded'])
            ->selectRaw('COALESCE(SUM(sales.tax_amount * (1 - sales.refunded_amount / NULLIF(sales.grand_total, 0))), 0) as tax')->first();
        $expenses = round((float) $this->expensesQuery($filters, $from, $to)->sum('amount'), 2);
        $gross = $this->withProfit($totals);

        return response()->json([
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'group_by' => $groupBy,
            'summary' => [
                ...$gross,
                'tax_collected' => round((float) $tax->tax, 2),
                'operating_expenses' => $expenses,
                'net_profit' => round($gross['gross_profit'] - $expenses, 2),
                'net_margin_percent' => $gross['revenue'] > 0 ? round(($gross['gross_profit'] - $expenses) / $gross['revenue'] * 100, 2) : 0,
                'average_transaction' => (int) $totals['transactions'] > 0 ? round((float) $totals['revenue'] / (int) $totals['transactions'], 2) : 0,
                'voided_count' => (int) $voided['count'], 'voided_amount' => round((float) $voided['amount'], 2),
            ],
            'rows' => $rows,
        ]);
    }

    private function salesQuery(array $filters, Carbon $from, Carbon $to, string|array $status): Builder
    {
        return DB::table('sales')->whereIn('sales.status', (array) $status)
            ->whereBetween('sales.completed_at', [$from, $to])
            ->when($filters['channel'] ?? null, fn ($q, $channel) => $q->where('sales.channel', $channel))
            ->when($filters['event_id'] ?? null, fn ($q, $eventId) => $q->where('sales.event_id', $eventId));
    }

    /**
     * Expenses tied to an event count only toward that event; expenses without an
     * event are store overhead. Channel/event filters narrow them the same way.
     */
    private function expensesQuery(array $filters, Carbon $from, Carbon $to): Builder
    {
        return DB::table('expenses')->whereBetween('expense_date', [$from->toDateString(), $to->toDateString()])
            ->when(($filters['channel'] ?? null) === 'event', fn ($q) => $q->whereNotNull('event_id'))
            ->when(($filters['channel'] ?? null) === 'store', fn ($q) => $q->whereNull('event_id'))
            ->when($filters['event_id'] ?? null, fn ($q, $eventId) => $q->where('event_id', $eventId));
    }

    private function itemsQuery(array $filters, Carbon $from, Carbon $to): Builder
    {
        return $this->salesQuery($filters, $from, $to, ['completed', 'refunded'])
            ->join('sale_items', 'sale_items.sale_id', '=', 'sales.id');
    }

    private function grouped(Builder $query, string $groupBy): Builder
    {
        $metrics = 'SUM('.self::NET_QTY.') as quantity, SUM('.self::NET_LINE.') as revenue, '.
            'SUM(sale_items.unit_cost_snapshot * '.self::NET_QTY.') as cost, '.
            'SUM('.self::NET_DISCOUNT.') as discount, COUNT(DISTINCT sales.id) as transactions';

        return match ($groupBy) {
            'event' => $query->leftJoin('events', 'events.id', '=', 'sales.event_id')
                ->selectRaw("sales.event_id as id, COALESCE(MAX(events.name), 'Toko Utama') as label, MAX(events.event_code) as code, $metrics")
                ->groupBy('sales.event_id')->orderByDesc('revenue'),
            'sales_person' => $query->join('users', 'users.id', '=', DB::raw('COALESCE(sales.sales_person_id, sales.cashier_id)'))
                ->selectRaw("users.id as id, MAX(users.name) as label, MAX(users.email) as code, $metrics")
                ->groupBy('users.id')->orderByDesc('revenue'),
            'day' => $query->selectRaw("DATE(sales.completed_at) as id, DATE(sales.completed_at) as label, NULL as code, $metrics")
                ->groupBy(DB::raw('DATE(sales.completed_at)'))->orderBy('id'),
            'category' => $query->leftJoin('products', 'products.id', '=', 'sale_items.product_id')
                ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
                ->selectRaw("products.category_id as id, COALESCE(MAX(categories.name), 'Tanpa kategori') as label, NULL as code, $metrics")
                ->groupBy('products.category_id')->orderByDesc('revenue'),
            'product_group' => $query->leftJoin('products', 'products.id', '=', 'sale_items.product_id')
                ->leftJoin('products as parents', 'parents.id', '=', 'products.parent_id')
                ->selectRaw("COALESCE(products.parent_id, sale_items.product_id) as id, COALESCE(MAX(parents.name), MAX(sale_items.product_name_snapshot)) as label, COALESCE(MAX(parents.sku), MAX(sale_items.sku_snapshot)) as code, $metrics")
                ->groupBy(DB::raw('COALESCE(products.parent_id, sale_items.product_id)'))->orderByDesc('revenue'),
            default => $query->selectRaw("sale_items.product_id as id, MAX(sale_items.product_name_snapshot) as label, MAX(sale_items.sku_snapshot) as code, $metrics")
                ->groupBy('sale_items.product_id')->orderByDesc('revenue'),
        };
    }

    private function withProfit(array $row): array
    {
        $revenue = round((float) $row['revenue'], 2);
        $cost = round((float) $row['cost'], 2);
        $profit = round($revenue - $cost, 2);

        return [
            ...$row,
            'quantity' => (int) $row['quantity'], 'transactions' => (int) $row['transactions'],
            'revenue' => $revenue, 'cost' => $cost, 'discount' => round((float) $row['discount'], 2),
            'gross_profit' => $profit, 'margin_percent' => $revenue > 0 ? round($profit / $revenue * 100, 2) : 0,
        ];
    }

    private function csv(array $rows, string $groupBy, Carbon $from, Carbon $to): StreamedResponse
    {
        $labels = ['product' => 'Produk', 'product_group' => 'Produk (gabung varian)', 'event' => 'Event', 'sales_person' => 'Sales/Kasir', 'day' => 'Tanggal', 'category' => 'Kategori'];
        $filename = sprintf('laporan-laba-%s-%s-%s.csv', $groupBy, $from->toDateString(), $to->toDateString());

        return response()->streamDownload(function () use ($rows, $groupBy, $labels): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows Indonesian text correctly.
            fputcsv($out, [$labels[$groupBy], 'Kode', 'Qty', 'Transaksi', 'Omzet Bersih', 'Diskon', 'HPP', 'Laba Kotor', 'Margin %'], ';');
            foreach ($rows as $row) {
                fputcsv($out, [
                    $this->safeCell((string) $row['label']), $this->safeCell((string) ($row['code'] ?? '')), $row['quantity'], $row['transactions'],
                    $row['revenue'], $row['discount'], $row['cost'], $row['gross_profit'], $row['margin_percent'],
                ], ';');
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Prevent spreadsheet formula injection from product or user names. */
    private function safeCell(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }
}

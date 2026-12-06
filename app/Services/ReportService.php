<?php

namespace App\Services;

use App\Http\Controllers\OrderController;
use App\Models\Customer;
use App\Models\ExportHistory;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class ReportService
{
    public function getReportData(
        string $dateFrom = '',
        string $dateTo = '',
        string $rawStatus = 'delivered',
        int $exportLimit = 5,
    ): array {
        $status = in_array($rawStatus, OrderController::STATUSES, true) ? $rawStatus : 'delivered';
        $exportLimit = max(5, min(20, $exportLimit));

        $applyOrderFilters = function ($query, string $prefix = '') use ($dateFrom, $dateTo, $status): void {
            $col = fn (string $c) => $prefix !== '' ? "{$prefix}.{$c}" : $c;
            $query->where($col('status'), $status);
            if ($dateFrom !== '' || $dateTo !== '') {
                $query->whereRaw($col('ordered_at')." GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]*'");
                if ($dateFrom !== '') {
                    $query->where($col('ordered_at'), '>=', $dateFrom);
                }
                if ($dateTo !== '') {
                    $query->where($col('ordered_at'), '<=', $dateTo.' 23:59:59');
                }
            }
        };

        $orderTotalsQuery = DB::table('orders');
        $applyOrderFilters($orderTotalsQuery);
        $orderTotals = $orderTotalsQuery
            ->selectRaw('COUNT(*) as order_count')
            ->selectRaw('COALESCE(SUM(COALESCE(order_discount, 0)), 0) as discounts')
            ->selectRaw('COALESCE(SUM(COALESCE(commission_amount, 0)), 0) as commissions')
            ->first();

        $itemTotalsQuery = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('plants', 'plants.id', '=', 'order_items.plant_id');
        $applyOrderFilters($itemTotalsQuery, 'orders');
        $itemTotals = $itemTotalsQuery
            ->selectRaw('COALESCE(SUM(order_items.quantity), 0) as units_sold')
            ->selectRaw('COALESCE(SUM(order_items.quantity * COALESCE(order_items.unit_price, plants.price, 0)), 0) as gross_revenue')
            ->selectRaw('COALESCE(SUM(order_items.quantity * COALESCE(order_items.cost_price, plants.cost_price, 0)), 0) as cost')
            ->first();

        $orderCount = (int) ($orderTotals->order_count ?? 0);
        $gross = (float) ($itemTotals->gross_revenue ?? 0);
        $discounts = (float) ($orderTotals->discounts ?? 0);
        $net = max(0.0, $gross - $discounts);
        $cost = (float) ($itemTotals->cost ?? 0);
        $commissions = (float) ($orderTotals->commissions ?? 0);
        $netProfit = $net - $cost - $commissions;

        $trends = $this->buildMultiPeriodTrends($applyOrderFilters);

        $undatedQuery = DB::table('orders')
            ->whereRaw("ordered_at NOT GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]*'");
        $applyOrderFilters($undatedQuery);
        $undatedOrdersCount = $undatedQuery->count();

        // Classification breakdown with cost, profit, margin %, and share %
        $byClassQuery = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('plants', 'plants.id', '=', 'order_items.plant_id')
            ->leftJoin('classifications', 'classifications.id', '=', 'plants.classification_id');
        $applyOrderFilters($byClassQuery, 'orders');
        $byClassification = $byClassQuery
            ->selectRaw("COALESCE(classifications.name, 'Uncategorized') as classification")
            ->selectRaw('COALESCE(SUM(order_items.quantity), 0) as units_sold')
            ->selectRaw('COALESCE(SUM(order_items.quantity * COALESCE(order_items.unit_price, plants.price, 0)), 0) as revenue')
            ->selectRaw('COALESCE(SUM(order_items.quantity * COALESCE(order_items.cost_price, plants.cost_price, 0)), 0) as cost')
            ->groupBy('classifications.name')
            ->orderByDesc('revenue')
            ->get()
            ->map(function ($r) use ($gross): array {
                $rev = (float) $r->revenue;
                $c = (float) $r->cost;
                $prof = $rev - $c;

                return [
                    'classification' => $r->classification,
                    'units_sold' => (int) $r->units_sold,
                    'revenue' => round($rev, 2),
                    'cost' => round($c, 2),
                    'profit' => round($prof, 2),
                    'margin_pct' => $rev > 0 ? round(($prof / $rev) * 100, 1) : 0.0,
                    'revenue_share_pct' => $gross > 0 ? round(($rev / $gross) * 100, 1) : 0.0,
                ];
            })
            ->values()
            ->all();

        // Price tier breakdown
        $tierOrdersQuery = DB::table('orders');
        $applyOrderFilters($tierOrdersQuery);
        $tierDiscounts = $tierOrdersQuery
            ->selectRaw('price_type, COUNT(*) as order_count, COALESCE(SUM(COALESCE(order_discount, 0)), 0) as discounts')
            ->groupBy('price_type')
            ->get()
            ->keyBy('price_type');

        $tierItemsQuery = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('plants', 'plants.id', '=', 'order_items.plant_id');
        $applyOrderFilters($tierItemsQuery, 'orders');
        $tierItems = $tierItemsQuery
            ->selectRaw('orders.price_type, COALESCE(SUM(order_items.quantity * COALESCE(order_items.unit_price, plants.price, 0)), 0) as gross')
            ->groupBy('orders.price_type')
            ->pluck('gross', 'price_type');

        $byPriceTier = [];
        foreach (OrderController::PRICE_TYPES as $tier) {
            $ord = $tierDiscounts->get($tier);
            $tierGross = (float) ($tierItems[$tier] ?? 0);
            $tierDisc = (float) ($ord->discounts ?? 0);
            $tierNet = max(0.0, $tierGross - $tierDisc);
            $byPriceTier[] = [
                'price_type' => $tier,
                'order_count' => (int) ($ord->order_count ?? 0),
                'revenue' => round($tierNet, 2),
                'revenue_share_pct' => $net > 0 ? round(($tierNet / $net) * 100, 1) : 0.0,
            ];
        }

        // Top 10 plants by profit/revenue
        $topPlantsQuery = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('plants', 'plants.id', '=', 'order_items.plant_id')
            ->leftJoin('classifications', 'classifications.id', '=', 'plants.classification_id');
        $applyOrderFilters($topPlantsQuery, 'orders');
        $topPlants = $topPlantsQuery
            ->selectRaw('plants.id, plants.name, COALESCE(classifications.name, "Uncategorized") as classification')
            ->selectRaw('COALESCE(SUM(order_items.quantity), 0) as units_sold')
            ->selectRaw('COALESCE(SUM(order_items.quantity * COALESCE(order_items.unit_price, plants.price, 0)), 0) as revenue')
            ->selectRaw('COALESCE(SUM(order_items.quantity * COALESCE(order_items.cost_price, plants.cost_price, 0)), 0) as cost')
            ->groupBy('plants.id', 'plants.name', 'classifications.name')
            ->orderByDesc('revenue')
            ->limit(10)
            ->get()
            ->map(function ($r): array {
                $rev = (float) $r->revenue;
                $c = (float) $r->cost;
                $prof = $rev - $c;

                return [
                    'id' => (int) $r->id,
                    'name' => $r->name,
                    'classification' => $r->classification,
                    'units_sold' => (int) $r->units_sold,
                    'revenue' => round($rev, 2),
                    'cost' => round($c, 2),
                    'profit' => round($prof, 2),
                    'margin_pct' => $rev > 0 ? round(($prof / $rev) * 100, 1) : 0.0,
                ];
            })
            ->values()
            ->all();

        // Top 10 customers by spend in selected filter
        $custGrossSub = DB::table('orders')
            ->join('order_items', 'orders.id', '=', 'order_items.order_id')
            ->join('plants', 'plants.id', '=', 'order_items.plant_id');
        $applyOrderFilters($custGrossSub, 'orders');
        $custGrossSub->selectRaw('orders.customer_id, COALESCE(SUM(order_items.quantity * COALESCE(order_items.unit_price, plants.price, 0)), 0) as gross_spent')
            ->groupBy('orders.customer_id');

        $custOrderSub = DB::table('orders');
        $applyOrderFilters($custOrderSub);
        $custOrderSub->selectRaw('customer_id, COUNT(*) as order_count, COALESCE(SUM(COALESCE(order_discount, 0)), 0) as total_discount')
            ->groupBy('customer_id');

        $topCustomers = DB::table('customers')
            ->joinSub($custOrderSub, 'co', 'co.customer_id', '=', 'customers.id')
            ->leftJoinSub($custGrossSub, 'cg', 'cg.customer_id', '=', 'customers.id')
            ->selectRaw('customers.id, customers.first_name, customers.last_name, customers.contact_no, co.order_count')
            ->selectRaw('COALESCE(cg.gross_spent, 0) - COALESCE(co.total_discount, 0) as total_spent')
            ->orderByDesc('total_spent')
            ->limit(10)
            ->get()
            ->map(fn ($r) => [
                'id' => (int) $r->id,
                'full_name' => trim(($r->first_name ?? '').' '.($r->last_name ?? '')),
                'contact_no' => $r->contact_no,
                'order_count' => (int) $r->order_count,
                'total_spent' => round(max(0.0, (float) $r->total_spent), 2),
            ])
            ->values()
            ->all();

        // Customer lead conversion funnel
        $leadCounts = Customer::query()
            ->selectRaw('lead_status, COUNT(*) as total')
            ->groupBy('lead_status')
            ->pluck('total', 'lead_status');
        $converted = (int) ($leadCounts['converted'] ?? 0);
        $noReply = (int) ($leadCounts['no_reply'] ?? 0);
        $newLeads = (int) ($leadCounts['new'] ?? 0);
        $totalLeads = $converted + $noReply + $newLeads;

        // Limited export history
        $exportHistoryTotal = ExportHistory::count();
        $exports = ExportHistory::query()
            ->with('exporter:id,username,name')
            ->select(['id', 'file_name', 'report_type', 'exported_by_user_id', 'exported_at'])
            ->selectRaw('LENGTH(file_data) as file_bytes')
            ->orderByDesc('id')
            ->limit($exportLimit)
            ->get()
            ->map(fn (ExportHistory $e) => [
                'id' => $e->id,
                'file_name' => $e->file_name,
                'report_type' => $e->report_type,
                'exported_by' => $e->exporter?->name ?? $e->exporter?->username ?? 'Admin',
                'exported_at' => $e->exported_at?->toDateTimeString() ?? (string) $e->getRawOriginal('exported_at'),
                'file_bytes' => (int) ($e->file_bytes ?? 0),
            ])
            ->values()
            ->all();

        return [
            'summary' => [
                'order_count' => $orderCount,
                'units_sold' => (int) ($itemTotals->units_sold ?? 0),
                'gross_revenue' => round($gross, 2),
                'discounts' => round($discounts, 2),
                'net_revenue' => round($net, 2),
                'cost' => round($cost, 2),
                'commissions' => round($commissions, 2),
                'net_profit' => round($netProfit, 2),
                'avg_order_value' => $orderCount > 0 ? round($net / $orderCount, 2) : 0.0,
                'profit_margin_pct' => $net > 0 ? round(($netProfit / $net) * 100, 1) : 0.0,
            ],
            'monthlyTrend' => $trends['monthly_trend'],
            'dailyTrend' => $trends['daily_trend'],
            'weeklyTrend' => $trends['weekly_trend'],
            'yearlyTrend' => $trends['yearly_trend'],
            'undatedOrdersCount' => $undatedOrdersCount,
            'byClassification' => $byClassification,
            'byPriceTier' => $byPriceTier,
            'topPlants' => $topPlants,
            'topCustomers' => $topCustomers,
            'leadFunnel' => [
                'total' => $totalLeads,
                'converted' => $converted,
                'no_reply' => $noReply,
                'new' => $newLeads,
                'conversion_rate_pct' => $totalLeads > 0 ? round(($converted / $totalLeads) * 100, 1) : 0.0,
            ],
            'exportHistory' => $exports,
            'exportHistoryTotal' => $exportHistoryTotal,
            'exportLimit' => $exportLimit,
            'filters' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'status' => $status,
            ],
        ];
    }

    /**
     * Build daily, weekly, monthly, and yearly sales trends for a shared order-filter callback.
     *
     * @return array{
     *     daily_trend: array<int, array<string, int|float|string>>,
     *     weekly_trend: array<int, array<string, int|float|string>>,
     *     monthly_trend: array<int, array<string, int|float|string>>,
     *     yearly_trend: array<int, array<string, int|float|string>>
     * }
     */
    public function buildMultiPeriodTrends(callable $applyOrderFilters): array
    {
        $dailyTrend = $this->aggregateByDatePrefix($applyOrderFilters, '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]*', 10, 'date');

        return [
            'daily_trend' => $dailyTrend,
            'weekly_trend' => $this->aggregateWeeklyFromDaily($dailyTrend),
            'monthly_trend' => $this->aggregateByDatePrefix($applyOrderFilters, '[0-9][0-9][0-9][0-9]-[0-9][0-9]*', 7, 'month'),
            'yearly_trend' => $this->aggregateByDatePrefix($applyOrderFilters, '[0-9][0-9][0-9][0-9]*', 4, 'year'),
        ];
    }

    /**
     * Aggregate order metrics by an ordered_at date prefix while keeping discounts/commissions at the order level.
     *
     * @return array<int, array<string, int|float|string>>
     */
    private function aggregateByDatePrefix(
        callable $applyOrderFilters,
        string $globPattern,
        int $prefixLength,
        string $keyName,
    ): array {
        $ordersQuery = DB::table('orders')->whereRaw("ordered_at GLOB '{$globPattern}'");
        $applyOrderFilters($ordersQuery);
        $orderRows = $ordersQuery
            ->selectRaw("substr(ordered_at, 1, {$prefixLength}) as period_key")
            ->selectRaw('COUNT(*) as order_count')
            ->selectRaw('COALESCE(SUM(COALESCE(order_discount, 0)), 0) as discounts')
            ->selectRaw('COALESCE(SUM(COALESCE(commission_amount, 0)), 0) as commissions')
            ->groupBy('period_key')
            ->orderBy('period_key')
            ->get()
            ->keyBy('period_key');

        $itemsQuery = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('plants', 'plants.id', '=', 'order_items.plant_id')
            ->whereRaw("orders.ordered_at GLOB '{$globPattern}'");
        $applyOrderFilters($itemsQuery, 'orders');
        $itemRows = $itemsQuery
            ->selectRaw("substr(orders.ordered_at, 1, {$prefixLength}) as period_key")
            ->selectRaw('COALESCE(SUM(order_items.quantity), 0) as units_sold')
            ->selectRaw('COALESCE(SUM(order_items.quantity * COALESCE(order_items.unit_price, plants.price, 0)), 0) as gross_revenue')
            ->selectRaw('COALESCE(SUM(order_items.quantity * COALESCE(order_items.cost_price, plants.cost_price, 0)), 0) as cost')
            ->groupBy('period_key')
            ->orderBy('period_key')
            ->get()
            ->keyBy('period_key');

        $trend = [];
        foreach ($orderRows as $key => $ord) {
            $itemRow = $itemRows->get($key);
            $grossRev = (float) ($itemRow->gross_revenue ?? 0);
            $disc = (float) ($ord->discounts ?? 0);
            $netRev = $grossRev - $disc;
            $cost = (float) ($itemRow->cost ?? 0);
            $comm = (float) ($ord->commissions ?? 0);
            $profit = $netRev - $cost - $comm;

            $trend[] = [
                $keyName => (string) $key,
                'order_count' => (int) $ord->order_count,
                'units_sold' => (int) ($itemRow->units_sold ?? 0),
                'revenue' => round($netRev, 2),
                'profit' => round($profit, 2),
                'margin_pct' => $netRev > 0 ? round(($profit / $netRev) * 100, 1) : 0.0,
            ];
        }

        return $trend;
    }

    /**
     * Roll up daily trend rows into ISO Monday–Sunday calendar weeks sorted chronologically.
     *
     * @param  array<int, array<string, int|float|string>>  $dailyTrend
     * @return array<int, array<string, int|float|string>>
     */
    private function aggregateWeeklyFromDaily(array $dailyTrend): array
    {
        $buckets = [];

        foreach ($dailyTrend as $day) {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', (string) $day['date']);
            if ($date === false) {
                continue;
            }

            $weekStart = $date->startOfWeek(CarbonInterface::MONDAY);
            $weekEnd = $date->endOfWeek(CarbonInterface::SUNDAY);
            $weekKey = $weekStart->toDateString();

            if (! isset($buckets[$weekKey])) {
                $buckets[$weekKey] = [
                    'week' => $weekStart->format('o-\WW'),
                    'week_start' => $weekKey,
                    'week_end' => $weekEnd->toDateString(),
                    'label' => $weekStart->format('M j').' – '.$weekEnd->format('M j, Y'),
                    'short_label' => $weekStart->format('M j'),
                    'order_count' => 0,
                    'units_sold' => 0,
                    'revenue' => 0.0,
                    'profit' => 0.0,
                ];
            }

            $buckets[$weekKey]['order_count'] += (int) $day['order_count'];
            $buckets[$weekKey]['units_sold'] += (int) $day['units_sold'];
            $buckets[$weekKey]['revenue'] += (float) $day['revenue'];
            $buckets[$weekKey]['profit'] += (float) $day['profit'];
        }

        ksort($buckets);

        return array_values(array_map(function (array $row): array {
            $rev = round($row['revenue'], 2);
            $prof = round($row['profit'], 2);
            $row['revenue'] = $rev;
            $row['profit'] = $prof;
            $row['margin_pct'] = $rev > 0 ? round(($prof / $rev) * 100, 1) : 0.0;

            return $row;
        }, $buckets));
    }
}

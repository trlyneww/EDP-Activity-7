<?php

namespace App\Services;

use App\Http\Controllers\OrderController;
use App\Models\Delivery;
use App\Models\ExportHistory;
use App\Models\OrderItem;
use App\Models\PlantLoss;
use App\Models\PlantLossItem;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class ReportService
{
    public const RESTOCK_MODES = ['all', 'stock_applied', 'history_only'];

    public function __construct(private readonly DeliveryService $deliveryService)
    {
    }

    public function effectiveQuantityExpr(string $status, string $itemAlias = 'order_items', string $orderAlias = 'orders'): string
    {
        if ($status === 'delivered') {
            return "CASE WHEN {$orderAlias}.status = 'partially_delivered' THEN {$itemAlias}.delivered_quantity ELSE {$itemAlias}.quantity END";
        }
        if ($status === 'partially_delivered') {
            return "MAX(0, {$itemAlias}.quantity - {$itemAlias}.delivered_quantity)";
        }

        return "{$itemAlias}.quantity";
    }

    public function effectiveDiscountExpr(string $status, string $orderAlias = 'orders'): string
    {
        if (! in_array($status, ['delivered', 'partially_delivered'], true)) {
            return "COALESCE({$orderAlias}.order_discount, 0)";
        }

        $subQty = $status === 'delivered' ? 'oi.delivered_quantity' : 'MAX(0, oi.quantity - oi.delivered_quantity)';

        return "CASE WHEN {$orderAlias}.status = 'partially_delivered' THEN COALESCE({$orderAlias}.order_discount, 0) * (CASE WHEN (SELECT COALESCE(SUM(oi.quantity * COALESCE(oi.unit_price, p.price, 0)), 0) FROM order_items oi JOIN plants p ON p.id = oi.plant_id WHERE oi.order_id = {$orderAlias}.id) > 0 THEN (1.0 * (SELECT COALESCE(SUM({$subQty} * COALESCE(oi.unit_price, p.price, 0)), 0) FROM order_items oi JOIN plants p ON p.id = oi.plant_id WHERE oi.order_id = {$orderAlias}.id) / (SELECT COALESCE(SUM(oi.quantity * COALESCE(oi.unit_price, p.price, 0)), 0) FROM order_items oi JOIN plants p ON p.id = oi.plant_id WHERE oi.order_id = {$orderAlias}.id)) ELSE 0 END) ELSE COALESCE({$orderAlias}.order_discount, 0) END";
    }

    public function effectiveShippingFeeExpr(string $status, string $orderAlias = 'orders'): string
    {
        if (! in_array($status, ['delivered', 'partially_delivered'], true)) {
            return "COALESCE({$orderAlias}.shipping_fee, 0)";
        }

        $subQty = $status === 'delivered' ? 'oi.delivered_quantity' : 'MAX(0, oi.quantity - oi.delivered_quantity)';

        return "CASE WHEN {$orderAlias}.status = 'partially_delivered' THEN COALESCE({$orderAlias}.shipping_fee, 0) * (CASE WHEN (SELECT COALESCE(SUM(oi.quantity * COALESCE(oi.unit_price, p.price, 0)), 0) FROM order_items oi JOIN plants p ON p.id = oi.plant_id WHERE oi.order_id = {$orderAlias}.id) > 0 THEN (1.0 * (SELECT COALESCE(SUM({$subQty} * COALESCE(oi.unit_price, p.price, 0)), 0) FROM order_items oi JOIN plants p ON p.id = oi.plant_id WHERE oi.order_id = {$orderAlias}.id) / (SELECT COALESCE(SUM(oi.quantity * COALESCE(oi.unit_price, p.price, 0)), 0) FROM order_items oi JOIN plants p ON p.id = oi.plant_id WHERE oi.order_id = {$orderAlias}.id)) ELSE 0 END) ELSE COALESCE({$orderAlias}.shipping_fee, 0) END";
    }

    public function getReportData(
        string $dateFrom = '',
        string $dateTo = '',
        string $rawStatus = 'delivered',
        int $exportLimit = 5,
        string $rawRestockMode = 'all',
    ): array {
        $status = in_array($rawStatus, OrderController::STATUSES, true) ? $rawStatus : 'delivered';
        $restockMode = in_array($rawRestockMode, self::RESTOCK_MODES, true) ? $rawRestockMode : 'all';
        $exportLimit = max(5, min(20, $exportLimit));

        $effectiveStatuses = $status === 'delivered' ? ['delivered', 'partially_delivered'] : [$status];
        $qtyExpr = $this->effectiveQuantityExpr($status);
        $discountExpr = $this->effectiveDiscountExpr($status);
        $shippingExpr = $this->effectiveShippingFeeExpr($status);

        $applyOrderFilters = function ($query, string $prefix = '') use ($dateFrom, $dateTo, $effectiveStatuses): void {
            $col = fn (string $c) => $prefix !== '' ? "{$prefix}.{$c}" : $c;
            $query->whereIn($col('status'), $effectiveStatuses);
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
            ->selectRaw("COALESCE(SUM({$discountExpr}), 0) as discounts")
            ->selectRaw("COALESCE(SUM({$shippingExpr}), 0) as shipping_fees")
            ->selectRaw('COALESCE(SUM(COALESCE(commission_amount, 0) + COALESCE(secondary_commission_amount, 0)), 0) as commissions')
            ->first();

        $itemTotalsQuery = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('plants', 'plants.id', '=', 'order_items.plant_id');
        $applyOrderFilters($itemTotalsQuery, 'orders');
        $itemTotals = $itemTotalsQuery
            ->selectRaw("COALESCE(SUM({$qtyExpr}), 0) as units_sold")
            ->selectRaw("COALESCE(SUM({$qtyExpr} * COALESCE(order_items.unit_price, plants.price, 0)), 0) as gross_revenue")
            ->selectRaw("COALESCE(SUM({$qtyExpr} * COALESCE(order_items.cost_price, plants.cost_price, 0)), 0) as cost")
            ->first();

        $orderCount = (int) ($orderTotals->order_count ?? 0);
        $gross = (float) ($itemTotals->gross_revenue ?? 0);
        $discounts = (float) ($orderTotals->discounts ?? 0);
        $shippingFees = (float) ($orderTotals->shipping_fees ?? 0);
        $net = max(0.0, $gross - $discounts) + $shippingFees;
        $cost = (float) ($itemTotals->cost ?? 0);
        $commissions = (float) ($orderTotals->commissions ?? 0);

        $deliveryTotals = $status === 'delivered'
            ? DB::table('deliveries')
                ->where('status', 'completed')
                ->when($dateFrom !== '', fn ($q) => $q->where('delivery_date', '>=', $dateFrom))
                ->when($dateTo !== '', fn ($q) => $q->where('delivery_date', '<=', $dateTo))
                ->selectRaw('COALESCE(SUM(COALESCE(driver_fee, 0)), 0) as driver_fees, COALESCE(SUM(COALESCE(other_expenses, 0)), 0) as other_expenses')
                ->first()
            : null;
        $totalDriverFees = (float) ($deliveryTotals->driver_fees ?? 0);
        $totalOtherExpenses = (float) ($deliveryTotals->other_expenses ?? 0);
        $totalDeliveryCosts = $totalDriverFees + $totalOtherExpenses;

        $generalExpenses = $status === 'delivered'
            ? (float) DB::table('expenses')
                ->whereNull('delivery_id')
                ->when($dateFrom !== '', fn ($q) => $q->where('expense_date', '>=', $dateFrom))
                ->when($dateTo !== '', fn ($q) => $q->where('expense_date', '<=', $dateTo))
                ->sum('amount')
            : 0.0;

        $lossTotalsByLoc = $status === 'delivered'
            ? DB::table('plant_losses')
                ->when($dateFrom !== '', fn ($q) => $q->where('lost_at', '>=', $dateFrom))
                ->when($dateTo !== '', fn ($q) => $q->where('lost_at', '<=', $dateTo))
                ->selectRaw('location, COALESCE(SUM(total_units), 0) as units, COALESCE(SUM(total_cost), 0) as cost')
                ->groupBy('location')
                ->get()
                ->keyBy('location')
            : collect();
        $deliveryPlantLosses = (float) ($lossTotalsByLoc->get('delivery')->cost ?? 0);
        $deliveryPlantLossUnits = (int) ($lossTotalsByLoc->get('delivery')->units ?? 0);
        $nurseryPlantLosses = (float) ($lossTotalsByLoc->get('nursery')->cost ?? 0);
        $nurseryPlantLossUnits = (int) ($lossTotalsByLoc->get('nursery')->units ?? 0);
        $totalPlantLosses = $deliveryPlantLosses + $nurseryPlantLosses;

        $netProfit = $net - $cost - $commissions - $totalDeliveryCosts - $generalExpenses - $deliveryPlantLosses;

        $trends = $this->buildMultiPeriodTrends($applyOrderFilters, $status, $dateFrom, $dateTo);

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
            ->selectRaw("COALESCE(SUM({$qtyExpr}), 0) as units_sold")
            ->selectRaw("COALESCE(SUM({$qtyExpr} * COALESCE(order_items.unit_price, plants.price, 0)), 0) as revenue")
            ->selectRaw("COALESCE(SUM({$qtyExpr} * COALESCE(order_items.cost_price, plants.cost_price, 0)), 0) as cost")
            ->groupBy('classifications.name')
            ->having('units_sold', '>', 0)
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
            ->selectRaw("price_type, COUNT(*) as order_count, COALESCE(SUM({$discountExpr}), 0) as discounts, COALESCE(SUM({$shippingExpr}), 0) as shipping_fees")
            ->groupBy('price_type')
            ->get()
            ->keyBy('price_type');

        $tierItemsQuery = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('plants', 'plants.id', '=', 'order_items.plant_id');
        $applyOrderFilters($tierItemsQuery, 'orders');
        $tierItems = $tierItemsQuery
            ->selectRaw("orders.price_type, COALESCE(SUM({$qtyExpr} * COALESCE(order_items.unit_price, plants.price, 0)), 0) as gross")
            ->groupBy('orders.price_type')
            ->pluck('gross', 'price_type');

        $byPriceTier = [];
        foreach (OrderController::PRICE_TYPES as $tier) {
            $ord = $tierDiscounts->get($tier);
            $tierGross = (float) ($tierItems[$tier] ?? 0);
            $tierDisc = (float) ($ord->discounts ?? 0);
            $tierShip = (float) ($ord->shipping_fees ?? 0);
            $tierNet = max(0.0, $tierGross - $tierDisc) + $tierShip;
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
            ->selectRaw("COALESCE(SUM({$qtyExpr}), 0) as units_sold")
            ->selectRaw("COALESCE(SUM({$qtyExpr} * COALESCE(order_items.unit_price, plants.price, 0)), 0) as revenue")
            ->selectRaw("COALESCE(SUM({$qtyExpr} * COALESCE(order_items.cost_price, plants.cost_price, 0)), 0) as cost")
            ->groupBy('plants.id', 'plants.name', 'classifications.name')
            ->having('units_sold', '>', 0)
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
        $custGrossSub->selectRaw("orders.customer_id, COALESCE(SUM({$qtyExpr} * COALESCE(order_items.unit_price, plants.price, 0)), 0) as gross_spent")
            ->groupBy('orders.customer_id');

        $custOrderSub = DB::table('orders');
        $applyOrderFilters($custOrderSub);
        $custOrderSub->selectRaw("customer_id, COUNT(*) as order_count, COALESCE(SUM({$discountExpr}), 0) as total_discount, COALESCE(SUM({$shippingExpr}), 0) as total_shipping")
            ->groupBy('customer_id');

        $topCustomers = DB::table('customers')
            ->joinSub($custOrderSub, 'co', 'co.customer_id', '=', 'customers.id')
            ->leftJoinSub($custGrossSub, 'cg', 'cg.customer_id', '=', 'customers.id')
            ->selectRaw('customers.id, customers.fb_name, customers.first_name, customers.last_name, customers.contact_no, co.order_count')
            ->selectRaw('COALESCE(cg.gross_spent, 0) - COALESCE(co.total_discount, 0) + COALESCE(co.total_shipping, 0) as total_spent')
            ->orderByDesc('total_spent')
            ->limit(10)
            ->get()
            ->map(function ($r): array {
                $fb = trim((string) ($r->fb_name ?? ''));
                $real = trim(($r->first_name ?? '').' '.($r->last_name ?? ''));

                return [
                    'id' => (int) $r->id,
                    'full_name' => ($fb !== '' && strtoupper($fb) !== 'N/A') ? $fb : ($real !== '' ? $real : 'Unknown Customer'),
                    'contact_no' => $r->contact_no,
                    'order_count' => (int) $r->order_count,
                    'total_spent' => round(max(0.0, (float) $r->total_spent), 2),
                ];
            })
            ->values()
            ->all();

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
                'shipping_fees' => round($shippingFees, 2),
                'net_revenue' => round($net, 2),
                'cost' => round($cost, 2),
                'commissions' => round($commissions, 2),
                'driver_fees' => round($totalDriverFees, 2),
                'other_expenses' => round($totalOtherExpenses, 2),
                'delivery_costs' => round($totalDeliveryCosts, 2),
                'general_expenses' => round($generalExpenses, 2),
                'delivery_plant_losses' => round($deliveryPlantLosses, 2),
                'delivery_plant_loss_units' => $deliveryPlantLossUnits,
                'nursery_plant_losses' => round($nurseryPlantLosses, 2),
                'nursery_plant_loss_units' => $nurseryPlantLossUnits,
                'total_plant_losses' => round($totalPlantLosses, 2),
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
            'exportHistory' => $exports,
            'exportHistoryTotal' => $exportHistoryTotal,
            'exportLimit' => $exportLimit,
            'restockAnalytics' => $this->buildRestockAnalytics($dateFrom, $dateTo, $restockMode),
            'deliveryAnalytics' => $this->buildDeliveryAnalytics($dateFrom, $dateTo),
            'plantLossAnalytics' => $this->buildPlantLossAnalytics($dateFrom, $dateTo),
            'filters' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'status' => $status,
                'restock_mode' => $restockMode,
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
    public function buildMultiPeriodTrends(
        callable $applyOrderFilters,
        string $status = 'delivered',
        string $dateFrom = '',
        string $dateTo = '',
    ): array {
        $dailyTrend = $this->aggregateByDatePrefix($applyOrderFilters, '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]*', 10, 'date', $status, $dateFrom, $dateTo);

        return [
            'daily_trend' => $dailyTrend,
            'weekly_trend' => $this->aggregateWeeklyFromDaily($dailyTrend),
            'monthly_trend' => $this->aggregateByDatePrefix($applyOrderFilters, '[0-9][0-9][0-9][0-9]-[0-9][0-9]*', 7, 'month', $status, $dateFrom, $dateTo),
            'yearly_trend' => $this->aggregateByDatePrefix($applyOrderFilters, '[0-9][0-9][0-9][0-9]*', 4, 'year', $status, $dateFrom, $dateTo),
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
        string $status = 'delivered',
        string $dateFrom = '',
        string $dateTo = '',
    ): array {
        $qtyExpr = $this->effectiveQuantityExpr($status);
        $discountExpr = $this->effectiveDiscountExpr($status);
        $shippingExpr = $this->effectiveShippingFeeExpr($status);

        $ordersQuery = DB::table('orders')->whereRaw("ordered_at GLOB '{$globPattern}'");
        $applyOrderFilters($ordersQuery);
        $orderRows = $ordersQuery
            ->selectRaw("substr(ordered_at, 1, {$prefixLength}) as period_key")
            ->selectRaw('COUNT(*) as order_count')
            ->selectRaw("COALESCE(SUM({$discountExpr}), 0) as discounts")
            ->selectRaw("COALESCE(SUM({$shippingExpr}), 0) as shipping_fees")
            ->selectRaw('COALESCE(SUM(COALESCE(commission_amount, 0) + COALESCE(secondary_commission_amount, 0)), 0) as commissions')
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
            ->selectRaw("COALESCE(SUM({$qtyExpr}), 0) as units_sold")
            ->selectRaw("COALESCE(SUM({$qtyExpr} * COALESCE(order_items.unit_price, plants.price, 0)), 0) as gross_revenue")
            ->selectRaw("COALESCE(SUM({$qtyExpr} * COALESCE(order_items.cost_price, plants.cost_price, 0)), 0) as cost")
            ->groupBy('period_key')
            ->orderBy('period_key')
            ->get()
            ->keyBy('period_key');

        if ($status === 'delivered') {
            $deliveryExpenseRows = DB::table('deliveries')
                ->where('status', 'completed')
                ->whereRaw("delivery_date GLOB '{$globPattern}'")
                ->when($dateFrom !== '', fn ($q) => $q->where('delivery_date', '>=', $dateFrom))
                ->when($dateTo !== '', fn ($q) => $q->where('delivery_date', '<=', $dateTo))
                ->selectRaw("substr(delivery_date, 1, {$prefixLength}) as period_key")
                ->selectRaw('COALESCE(SUM(COALESCE(driver_fee, 0) + COALESCE(other_expenses, 0)), 0) as delivery_costs')
                ->groupBy('period_key')
                ->havingRaw('COALESCE(SUM(COALESCE(driver_fee, 0) + COALESCE(other_expenses, 0)), 0) > 0')
                ->orderBy('period_key')
                ->get()
                ->keyBy('period_key');

            $generalExpenseRows = DB::table('expenses')
                ->whereNull('delivery_id')
                ->whereRaw("expense_date GLOB '{$globPattern}'")
                ->when($dateFrom !== '', fn ($q) => $q->where('expense_date', '>=', $dateFrom))
                ->when($dateTo !== '', fn ($q) => $q->where('expense_date', '<=', $dateTo))
                ->selectRaw("substr(expense_date, 1, {$prefixLength}) as period_key")
                ->selectRaw('COALESCE(SUM(COALESCE(amount, 0)), 0) as general_expenses')
                ->groupBy('period_key')
                ->havingRaw('COALESCE(SUM(COALESCE(amount, 0)), 0) > 0')
                ->orderBy('period_key')
                ->get()
                ->keyBy('period_key');

            $deliveryLossRows = DB::table('plant_losses')
                ->where('location', 'delivery')
                ->whereRaw("lost_at GLOB '{$globPattern}'")
                ->when($dateFrom !== '', fn ($q) => $q->where('lost_at', '>=', $dateFrom))
                ->when($dateTo !== '', fn ($q) => $q->where('lost_at', '<=', $dateTo))
                ->selectRaw("substr(lost_at, 1, {$prefixLength}) as period_key")
                ->selectRaw('COALESCE(SUM(COALESCE(total_cost, 0)), 0) as delivery_losses')
                ->groupBy('period_key')
                ->havingRaw('COALESCE(SUM(COALESCE(total_cost, 0)), 0) > 0')
                ->orderBy('period_key')
                ->get()
                ->keyBy('period_key');
        } else {
            $deliveryExpenseRows = collect();
            $generalExpenseRows = collect();
            $deliveryLossRows = collect();
        }

        $periodKeys = array_values(array_unique(array_merge(
            $orderRows->keys()->map(fn ($k) => (string) $k)->all(),
            $deliveryExpenseRows->keys()->map(fn ($k) => (string) $k)->all(),
            $generalExpenseRows->keys()->map(fn ($k) => (string) $k)->all(),
            $deliveryLossRows->keys()->map(fn ($k) => (string) $k)->all(),
        )));
        sort($periodKeys, SORT_STRING);

        $trend = [];
        foreach ($periodKeys as $key) {
            $ord = $orderRows->get($key);
            $itemRow = $itemRows->get($key);
            $grossRev = (float) ($itemRow->gross_revenue ?? 0);
            $disc = (float) ($ord->discounts ?? 0);
            $ship = (float) ($ord->shipping_fees ?? 0);
            $netRev = max(0.0, $grossRev - $disc) + $ship;
            $cost = (float) ($itemRow->cost ?? 0);
            $comm = (float) ($ord->commissions ?? 0);
            $deliveryExp = (float) ($deliveryExpenseRows->get($key)->delivery_costs ?? 0);
            $generalExp = (float) ($generalExpenseRows->get($key)->general_expenses ?? 0);
            $deliveryLoss = (float) ($deliveryLossRows->get($key)->delivery_losses ?? 0);
            $expenses = $deliveryExp + $generalExp + $deliveryLoss;
            $profit = $netRev - $cost - $comm - $expenses;

            $trend[] = [
                $keyName => (string) $key,
                'order_count' => (int) ($ord->order_count ?? 0),
                'units_sold' => (int) ($itemRow->units_sold ?? 0),
                'revenue' => round($netRev, 2),
                'expenses' => round($expenses, 2),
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
                    'expenses' => 0.0,
                    'profit' => 0.0,
                ];
            }

            $buckets[$weekKey]['order_count'] += (int) $day['order_count'];
            $buckets[$weekKey]['units_sold'] += (int) $day['units_sold'];
            $buckets[$weekKey]['revenue'] += (float) $day['revenue'];
            $buckets[$weekKey]['expenses'] += (float) ($day['expenses'] ?? 0);
            $buckets[$weekKey]['profit'] += (float) $day['profit'];
        }

        ksort($buckets);

        return array_values(array_map(function (array $row): array {
            $rev = round($row['revenue'], 2);
            $exp = round($row['expenses'], 2);
            $prof = round($row['profit'], 2);
            $row['revenue'] = $rev;
            $row['expenses'] = $exp;
            $row['profit'] = $prof;
            $row['margin_pct'] = $rev > 0 ? round(($prof / $rev) * 100, 1) : 0.0;

            return $row;
        }, $buckets));
    }

    /**
     * Build restock & supplier analytics (trends, supplier spend comparison, top restocked plants).
     *
     * @return array<string, mixed>
     */
    private function buildRestockAnalytics(string $dateFrom, string $dateTo, string $restockMode): array
    {
        $applyRestockFilters = function ($query, string $prefix = '') use ($dateFrom, $dateTo, $restockMode): void {
            $col = fn (string $c) => $prefix !== '' ? "{$prefix}.{$c}" : $c;
            if ($dateFrom !== '') {
                $query->where($col('restocked_at'), '>=', $dateFrom);
            }
            if ($dateTo !== '') {
                $query->where($col('restocked_at'), '<=', $dateTo);
            }
            if ($restockMode === 'stock_applied') {
                $query->where($col('stock_applied'), true);
            } elseif ($restockMode === 'history_only') {
                $query->where($col('stock_applied'), false);
            }
        };

        $restockQuery = DB::table('restocks')
            ->leftJoin('suppliers', 'suppliers.id', '=', 'restocks.supplier_id');
        $applyRestockFilters($restockQuery, 'restocks');

        $restocks = $restockQuery
            ->select([
                'restocks.id',
                'restocks.restocked_at',
                'restocks.supplier_id',
                'restocks.source',
                'restocks.stock_applied',
                'restocks.total_units',
                'restocks.total_cost',
                'suppliers.name as supplier_name',
            ])
            ->orderBy('restocks.restocked_at')
            ->orderBy('restocks.id')
            ->get();

        $batchCount = $restocks->count();
        $stockAppliedBatches = 0;
        $historyOnlyBatches = 0;
        $totalUnits = 0;
        $totalRestockSpend = 0.0;

        $dailyBuckets = [];
        $monthlyBuckets = [];
        $yearlyBuckets = [];
        $supplierMap = [];

        foreach ($restocks as $r) {
            $units = (int) $r->total_units;
            $spend = (float) $r->total_cost;
            $totalUnits += $units;
            $totalRestockSpend += $spend;
            if ((bool) $r->stock_applied) {
                $stockAppliedBatches++;
            } else {
                $historyOnlyBatches++;
            }

            $dateStr = substr((string) $r->restocked_at, 0, 10);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr) === 1) {
                if (! isset($dailyBuckets[$dateStr])) {
                    $dailyBuckets[$dateStr] = ['date' => $dateStr, 'batch_count' => 0, 'units' => 0, 'spend' => 0.0];
                }
                $dailyBuckets[$dateStr]['batch_count']++;
                $dailyBuckets[$dateStr]['units'] += $units;
                $dailyBuckets[$dateStr]['spend'] += $spend;

                $monthKey = substr($dateStr, 0, 7);
                if (! isset($monthlyBuckets[$monthKey])) {
                    $monthlyBuckets[$monthKey] = ['month' => $monthKey, 'batch_count' => 0, 'units' => 0, 'spend' => 0.0];
                }
                $monthlyBuckets[$monthKey]['batch_count']++;
                $monthlyBuckets[$monthKey]['units'] += $units;
                $monthlyBuckets[$monthKey]['spend'] += $spend;

                $yearKey = substr($dateStr, 0, 4);
                if (! isset($yearlyBuckets[$yearKey])) {
                    $yearlyBuckets[$yearKey] = ['year' => $yearKey, 'batch_count' => 0, 'units' => 0, 'spend' => 0.0];
                }
                $yearlyBuckets[$yearKey]['batch_count']++;
                $yearlyBuckets[$yearKey]['units'] += $units;
                $yearlyBuckets[$yearKey]['spend'] += $spend;
            }

            $supplierKey = $r->supplier_id !== null
                ? 'sup-'.$r->supplier_id
                : 'src-'.mb_strtolower(trim((string) ($r->source ?? '')) ?: 'unspecified');
            $supplierLabel = $r->supplier_name
                ?: (trim((string) ($r->source ?? '')) ?: 'Unspecified / Walk-in');

            if (! isset($supplierMap[$supplierKey])) {
                $supplierMap[$supplierKey] = [
                    'supplier_id' => $r->supplier_id !== null ? (int) $r->supplier_id : null,
                    'supplier_name' => $supplierLabel,
                    'restock_batches' => 0,
                    'restock_units' => 0,
                    'restock_spend' => 0.0,
                    'sourcing_trips_map' => [],
                    'sourcing_units' => 0,
                    'sourcing_spend' => 0.0,
                ];
            }
            $supplierMap[$supplierKey]['restock_batches']++;
            $supplierMap[$supplierKey]['restock_units'] += $units;
            $supplierMap[$supplierKey]['restock_spend'] += $spend;
        }

        // Delivery sourcing spend (filtered by delivery_date)
        $sourcingQuery = DB::table('delivery_sourcing_items')
            ->join('deliveries', 'deliveries.id', '=', 'delivery_sourcing_items.delivery_id')
            ->join('suppliers', 'suppliers.id', '=', 'delivery_sourcing_items.supplier_id')
            ->when($dateFrom !== '', fn ($q) => $q->where('deliveries.delivery_date', '>=', $dateFrom))
            ->when($dateTo !== '', fn ($q) => $q->where('deliveries.delivery_date', '<=', $dateTo))
            ->select([
                'delivery_sourcing_items.delivery_id',
                'delivery_sourcing_items.supplier_id',
                'delivery_sourcing_items.quantity',
                'delivery_sourcing_items.line_total',
                'suppliers.name as supplier_name',
            ])
            ->get();

        $deliverySourcingSpend = 0.0;
        $deliverySourcingUnits = 0;

        foreach ($sourcingQuery as $src) {
            $qty = (int) $src->quantity;
            $lineTotal = (float) $src->line_total;
            $deliverySourcingUnits += $qty;
            $deliverySourcingSpend += $lineTotal;

            $supplierKey = 'sup-'.$src->supplier_id;
            if (! isset($supplierMap[$supplierKey])) {
                $supplierMap[$supplierKey] = [
                    'supplier_id' => (int) $src->supplier_id,
                    'supplier_name' => $src->supplier_name,
                    'restock_batches' => 0,
                    'restock_units' => 0,
                    'restock_spend' => 0.0,
                    'sourcing_trips_map' => [],
                    'sourcing_units' => 0,
                    'sourcing_spend' => 0.0,
                ];
            }
            $supplierMap[$supplierKey]['sourcing_trips_map'][(int) $src->delivery_id] = true;
            $supplierMap[$supplierKey]['sourcing_units'] += $qty;
            $supplierMap[$supplierKey]['sourcing_spend'] += $lineTotal;
        }

        $combinedSpend = $totalRestockSpend + $deliverySourcingSpend;

        $bySupplier = array_map(function (array $row) use ($combinedSpend): array {
            $restockSpend = round($row['restock_spend'], 2);
            $sourcingSpend = round($row['sourcing_spend'], 2);
            $totalSpend = round($restockSpend + $sourcingSpend, 2);

            return [
                'supplier_id' => $row['supplier_id'],
                'supplier_name' => $row['supplier_name'],
                'restock_batches' => $row['restock_batches'],
                'restock_units' => $row['restock_units'],
                'restock_spend' => $restockSpend,
                'sourcing_trips' => count($row['sourcing_trips_map']),
                'sourcing_units' => $row['sourcing_units'],
                'sourcing_spend' => $sourcingSpend,
                'total_spend' => $totalSpend,
                'spend_share_pct' => $combinedSpend > 0 ? round(($totalSpend / $combinedSpend) * 100, 1) : 0.0,
            ];
        }, array_values($supplierMap));

        usort($bySupplier, fn (array $a, array $b) => $b['total_spend'] <=> $a['total_spend']);

        // Top restocked plants
        $topPlantsQuery = DB::table('restock_items')
            ->join('restocks', 'restocks.id', '=', 'restock_items.restock_id')
            ->join('plants', 'plants.id', '=', 'restock_items.plant_id')
            ->leftJoin('classifications', 'classifications.id', '=', 'plants.classification_id');
        $applyRestockFilters($topPlantsQuery, 'restocks');

        $topPlants = $topPlantsQuery
            ->selectRaw('plants.id as plant_id, plants.name, COALESCE(classifications.name, "Uncategorized") as classification')
            ->selectRaw('COUNT(DISTINCT restock_items.restock_id) as batch_count')
            ->selectRaw('COALESCE(SUM(restock_items.quantity), 0) as total_units')
            ->selectRaw('COALESCE(SUM(restock_items.line_total), 0) as total_spend')
            ->groupBy('plants.id', 'plants.name', 'classifications.name')
            ->orderByDesc('total_units')
            ->orderByDesc('total_spend')
            ->limit(15)
            ->get()
            ->map(function ($row): array {
                $units = (int) $row->total_units;
                $spend = (float) $row->total_spend;

                return [
                    'plant_id' => (int) $row->plant_id,
                    'name' => $row->name,
                    'classification' => $row->classification,
                    'batch_count' => (int) $row->batch_count,
                    'total_units' => $units,
                    'total_spend' => round($spend, 2),
                    'avg_unit_cost' => $units > 0 ? round($spend / $units, 2) : 0.0,
                ];
            })
            ->values()
            ->all();

        ksort($dailyBuckets);
        ksort($monthlyBuckets);
        ksort($yearlyBuckets);

        $dailyTrend = array_values(array_map(function (array $row): array {
            $row['spend'] = round($row['spend'], 2);

            return $row;
        }, $dailyBuckets));

        $weeklyBuckets = [];
        foreach ($dailyTrend as $day) {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $day['date']);
            if ($date === false) {
                continue;
            }
            $weekStart = $date->startOfWeek(CarbonInterface::MONDAY);
            $weekEnd = $date->endOfWeek(CarbonInterface::SUNDAY);
            $weekKey = $weekStart->toDateString();
            if (! isset($weeklyBuckets[$weekKey])) {
                $weeklyBuckets[$weekKey] = [
                    'week' => $weekStart->format('o-\WW'),
                    'week_start' => $weekKey,
                    'week_end' => $weekEnd->toDateString(),
                    'label' => $weekStart->format('M j').' – '.$weekEnd->format('M j, Y'),
                    'short_label' => $weekStart->format('M j'),
                    'batch_count' => 0,
                    'units' => 0,
                    'spend' => 0.0,
                ];
            }
            $weeklyBuckets[$weekKey]['batch_count'] += $day['batch_count'];
            $weeklyBuckets[$weekKey]['units'] += $day['units'];
            $weeklyBuckets[$weekKey]['spend'] += $day['spend'];
        }
        ksort($weeklyBuckets);

        return [
            'summary' => [
                'batch_count' => $batchCount,
                'stock_applied_batches' => $stockAppliedBatches,
                'history_only_batches' => $historyOnlyBatches,
                'total_units' => $totalUnits,
                'total_restock_spend' => round($totalRestockSpend, 2),
                'avg_batch_cost' => $batchCount > 0 ? round($totalRestockSpend / $batchCount, 2) : 0.0,
                'delivery_sourcing_spend' => round($deliverySourcingSpend, 2),
                'delivery_sourcing_units' => $deliverySourcingUnits,
                'combined_supplier_spend' => round($combinedSpend, 2),
            ],
            'trends' => [
                'daily' => $dailyTrend,
                'weekly' => array_values(array_map(function (array $row): array {
                    $row['spend'] = round($row['spend'], 2);

                    return $row;
                }, $weeklyBuckets)),
                'monthly' => array_values(array_map(function (array $row): array {
                    $row['spend'] = round($row['spend'], 2);

                    return $row;
                }, $monthlyBuckets)),
                'yearly' => array_values(array_map(function (array $row): array {
                    $row['spend'] = round($row['spend'], 2);

                    return $row;
                }, $yearlyBuckets)),
            ],
            'bySupplier' => $bySupplier,
            'topPlants' => $topPlants,
        ];
    }

    /**
     * Build bulk delivery scheduling & execution analytics (trends, Bicol areas, own vs supplier-sourced split).
     *
     * @return array<string, mixed>
     */
    private function buildDeliveryAnalytics(string $dateFrom, string $dateTo): array
    {
        $deliveries = Delivery::query()
            ->where('status', '!=', 'cancelled')
            ->with([
                'personnel:id,first_name,last_name',
                'sourcingItems.supplier:id,name',
                'orders.items.plant:id,name,price,cost_price',
                'deliveryOrderItems.order.items.plant:id,name,price,cost_price',
                'deliveryOrderItems.plant:id,name,price,cost_price',
            ])
            ->when($dateFrom !== '', fn ($q) => $q->where('delivery_date', '>=', $dateFrom))
            ->when($dateTo !== '', fn ($q) => $q->where('delivery_date', '<=', $dateTo))
            ->orderBy('delivery_date')
            ->orderBy('id')
            ->get();

        $totalTrips = $deliveries->count();
        $completedTrips = 0;
        $scheduledTrips = 0;
        $totalOrders = 0;
        $totalPlants = 0;
        $totalRevenue = 0.0;
        $totalProfit = 0.0;
        $totalDriverFees = 0.0;
        $totalOtherExpenses = 0.0;
        $totalDeliveryCosts = 0.0;
        $totalSourcingSpend = 0.0;
        $ownStockPlants = 0;
        $sourcedPlantsTotal = 0;

        $dailyBuckets = [];
        $monthlyBuckets = [];
        $yearlyBuckets = [];
        $areaMap = [];
        $tripSummaries = [];
        $sourceMap = [];
        $plantSourceMap = [];

        foreach ($deliveries as $delivery) {
            if ($delivery->status === 'completed') {
                $completedTrips++;
            } elseif ($delivery->status === 'scheduled') {
                $scheduledTrips++;
            }

            if ($delivery->status === 'completed' && $delivery->deliveryOrderItems->isNotEmpty()) {
                $grouped = $delivery->deliveryOrderItems->groupBy('order_id');
                $ordersCount = $grouped->count();
                $tripPlants = 0;
                $tripRevenue = 0.0;
                $tripCost = 0.0;

                foreach ($grouped as $tripItems) {
                    $ord = $tripItems->first()->order;
                    $fullGross = $ord ? (float) $ord->items->sum(
                        fn (OrderItem $i) => (float) ($i->unit_price ?? $i->plant?->price ?? 0) * (int) $i->quantity
                    ) : 0.0;

                    $subGross = 0.0;
                    $subCost = 0.0;
                    $subQty = 0;
                    foreach ($tripItems as $di) {
                        $q = (int) $di->quantity;
                        $subGross += (float) $di->unit_price * $q;
                        $subCost += (float) ($di->cost_price ?? $di->plant?->cost_price ?? 0) * $q;
                        $subQty += $q;
                    }
                    $disc = $ord ? (float) ($ord->order_discount ?? 0) : 0.0;
                    $subDisc = $fullGross > 0 ? $disc * ($subGross / $fullGross) : 0.0;
                    $ship = $ord ? max(0.0, (float) ($ord->shipping_fee ?? 0)) : 0.0;
                    $subShip = $fullGross > 0 ? $ship * ($subGross / $fullGross) : 0.0;
                    $tripRevenue += max(0.0, $subGross - $subDisc) + $subShip;
                    $tripCost += $subCost;
                    $tripPlants += $subQty;
                }
            } else {
                $ordersCount = $delivery->orders->count();
                $tripPlants = 0;
                $tripRevenue = 0.0;
                $tripCost = 0.0;

                foreach ($delivery->orders as $order) {
                    $fullGross = (float) $order->items->sum(
                        fn (OrderItem $i) => (float) ($i->unit_price ?? $i->plant?->price ?? 0) * (int) $i->quantity
                    );
                    $gross = (float) $order->items->sum(function (OrderItem $i) use ($delivery, $order): float {
                        $q = $delivery->status !== 'completed' && $order->status !== 'delivered'
                            ? max(0, (int) $i->quantity - (int) $i->delivered_quantity)
                            : (int) $i->quantity;

                        return (float) ($i->unit_price ?? $i->plant?->price ?? 0) * $q;
                    });
                    $cost = (float) $order->items->sum(function (OrderItem $i) use ($delivery, $order): float {
                        $q = $delivery->status !== 'completed' && $order->status !== 'delivered'
                            ? max(0, (int) $i->quantity - (int) $i->delivered_quantity)
                            : (int) $i->quantity;

                        return (float) ($i->cost_price ?? $i->plant?->cost_price ?? 0) * $q;
                    });
                    $disc = (float) ($order->order_discount ?? 0);
                    $appliedDisc = $delivery->status !== 'completed' && $order->status !== 'delivered' && $fullGross > 0
                        ? $disc * ($gross / $fullGross)
                        : $disc;
                    $ship = max(0.0, (float) ($order->shipping_fee ?? 0));
                    $appliedShip = $delivery->status !== 'completed' && $order->status !== 'delivered' && $fullGross > 0
                        ? $ship * ($gross / $fullGross)
                        : $ship;
                    $net = max(0.0, $gross - $appliedDisc) + $appliedShip;

                    $tripRevenue += $net;
                    $tripCost += $cost;
                    $tripPlants += (int) $order->items->sum(fn (OrderItem $i) => $delivery->status !== 'completed' && $order->status !== 'delivered'
                        ? max(0, (int) $i->quantity - (int) $i->delivered_quantity)
                        : (int) $i->quantity);
                }
            }

            $tripDriverFee = round((float) ($delivery->driver_fee ?? 0), 2);
            $tripOtherExpenses = round((float) ($delivery->other_expenses ?? 0), 2);
            $tripDeliveryCosts = round($tripDriverFee + $tripOtherExpenses, 2);
            $tripProfit = $tripRevenue - $tripCost - $tripDeliveryCosts;
            $tripSourcingSpend = (float) $delivery->sourcingItems->sum('line_total');
            $rawSourcedQty = (int) $delivery->sourcingItems->sum('quantity');
            $tripSourcedPlants = min($tripPlants, $rawSourcedQty);
            $tripOwnPlants = max(0, $tripPlants - $tripSourcedPlants);

            $totalOrders += $ordersCount;
            $totalPlants += $tripPlants;
            $totalRevenue += $tripRevenue;
            $totalProfit += $tripProfit;
            $totalDriverFees += $tripDriverFee;
            $totalOtherExpenses += $tripOtherExpenses;
            $totalDeliveryCosts += $tripDeliveryCosts;
            $totalSourcingSpend += $tripSourcingSpend;
            $ownStockPlants += $tripOwnPlants;
            $sourcedPlantsTotal += $tripSourcedPlants;

            $isCompleted = $delivery->status === 'completed' ? 1 : 0;
            $dateStr = substr((string) $delivery->delivery_date, 0, 10);

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr) === 1) {
                if (! isset($dailyBuckets[$dateStr])) {
                    $dailyBuckets[$dateStr] = [
                        'date' => $dateStr, 'trip_count' => 0, 'completed_count' => 0, 'order_count' => 0,
                        'plants_count' => 0, 'revenue' => 0.0, 'profit' => 0.0, 'sourcing_spend' => 0.0,
                    ];
                }
                $dailyBuckets[$dateStr]['trip_count']++;
                $dailyBuckets[$dateStr]['completed_count'] += $isCompleted;
                $dailyBuckets[$dateStr]['order_count'] += $ordersCount;
                $dailyBuckets[$dateStr]['plants_count'] += $tripPlants;
                $dailyBuckets[$dateStr]['revenue'] += $tripRevenue;
                $dailyBuckets[$dateStr]['profit'] += $tripProfit;
                $dailyBuckets[$dateStr]['sourcing_spend'] += $tripSourcingSpend;

                $monthKey = substr($dateStr, 0, 7);
                if (! isset($monthlyBuckets[$monthKey])) {
                    $monthlyBuckets[$monthKey] = [
                        'month' => $monthKey, 'trip_count' => 0, 'completed_count' => 0, 'order_count' => 0,
                        'plants_count' => 0, 'revenue' => 0.0, 'profit' => 0.0, 'sourcing_spend' => 0.0,
                    ];
                }
                $monthlyBuckets[$monthKey]['trip_count']++;
                $monthlyBuckets[$monthKey]['completed_count'] += $isCompleted;
                $monthlyBuckets[$monthKey]['order_count'] += $ordersCount;
                $monthlyBuckets[$monthKey]['plants_count'] += $tripPlants;
                $monthlyBuckets[$monthKey]['revenue'] += $tripRevenue;
                $monthlyBuckets[$monthKey]['profit'] += $tripProfit;
                $monthlyBuckets[$monthKey]['sourcing_spend'] += $tripSourcingSpend;

                $yearKey = substr($dateStr, 0, 4);
                if (! isset($yearlyBuckets[$yearKey])) {
                    $yearlyBuckets[$yearKey] = [
                        'year' => $yearKey, 'trip_count' => 0, 'completed_count' => 0, 'order_count' => 0,
                        'plants_count' => 0, 'revenue' => 0.0, 'profit' => 0.0, 'sourcing_spend' => 0.0,
                    ];
                }
                $yearlyBuckets[$yearKey]['trip_count']++;
                $yearlyBuckets[$yearKey]['completed_count'] += $isCompleted;
                $yearlyBuckets[$yearKey]['order_count'] += $ordersCount;
                $yearlyBuckets[$yearKey]['plants_count'] += $tripPlants;
                $yearlyBuckets[$yearKey]['revenue'] += $tripRevenue;
                $yearlyBuckets[$yearKey]['profit'] += $tripProfit;
                $yearlyBuckets[$yearKey]['sourcing_spend'] += $tripSourcingSpend;
            }

            $area = $delivery->area ?: 'Other';
            if (! isset($areaMap[$area])) {
                $areaMap[$area] = [
                    'area' => $area,
                    'trip_count' => 0,
                    'completed_trips' => 0,
                    'scheduled_trips' => 0,
                    'order_count' => 0,
                    'plants_count' => 0,
                    'revenue' => 0.0,
                    'profit' => 0.0,
                    'sourcing_spend' => 0.0,
                ];
            }
            $areaMap[$area]['trip_count']++;
            if ($delivery->status === 'completed') {
                $areaMap[$area]['completed_trips']++;
            } elseif ($delivery->status === 'scheduled') {
                $areaMap[$area]['scheduled_trips']++;
            }
            $areaMap[$area]['order_count'] += $ordersCount;
            $areaMap[$area]['plants_count'] += $tripPlants;
            $areaMap[$area]['revenue'] += $tripRevenue;
            $areaMap[$area]['profit'] += $tripProfit;
            $areaMap[$area]['sourcing_spend'] += $tripSourcingSpend;

            $tripSummaries[] = [
                'id' => $delivery->id,
                'delivery_date' => $delivery->delivery_date,
                'area' => $area,
                'status' => $delivery->status,
                'personnel_name' => $delivery->personnel
                    ? trim($delivery->personnel->first_name.' '.$delivery->personnel->last_name)
                    : null,
                'orders_count' => $ordersCount,
                'plants_count' => $tripPlants,
                'own_plants' => $tripOwnPlants,
                'sourced_plants' => $tripSourcedPlants,
                'revenue' => round($tripRevenue, 2),
                'profit' => round($tripProfit, 2),
                'driver_fee' => $tripDriverFee,
                'other_expenses' => $tripOtherExpenses,
                'delivery_costs' => $tripDeliveryCosts,
                'sourcing_spend' => round($tripSourcingSpend, 2),
            ];

            $sheet = $this->deliveryService->buildTripRevenueSheet($delivery);
            foreach ($sheet['rows'] as $row) {
                $sKey = $row['source_key'];
                if (! isset($sourceMap[$sKey])) {
                    $sourceMap[$sKey] = [
                        'source_key' => $sKey,
                        'supplier_id' => $row['supplier_id'],
                        'source_name' => $row['source_name'],
                        'is_own' => $row['is_own'],
                        'trip_ids' => [],
                        'plants_count' => 0,
                        'revenue' => 0.0,
                        'cost' => 0.0,
                        'sub_profit' => 0.0,
                    ];
                }
                $sourceMap[$sKey]['trip_ids'][$delivery->id] = true;
                $sourceMap[$sKey]['plants_count'] += (int) $row['qty'];
                $sourceMap[$sKey]['revenue'] += (float) $row['revenue'];
                $sourceMap[$sKey]['cost'] += (float) $row['total_cost'];
                $sourceMap[$sKey]['sub_profit'] += (float) $row['sub_profit'];

                $psKey = $row['plant_id'].'|'.$sKey;
                if (! isset($plantSourceMap[$psKey])) {
                    $plantSourceMap[$psKey] = [
                        'plant_id' => $row['plant_id'],
                        'plant_name' => $row['plant_name'],
                        'source_key' => $sKey,
                        'supplier_id' => $row['supplier_id'],
                        'source_name' => $row['source_name'],
                        'is_own' => $row['is_own'],
                        'trip_ids' => [],
                        'qty' => 0,
                        'revenue' => 0.0,
                        'total_cost' => 0.0,
                        'sub_profit' => 0.0,
                    ];
                }
                $plantSourceMap[$psKey]['trip_ids'][$delivery->id] = true;
                $plantSourceMap[$psKey]['qty'] += (int) $row['qty'];
                $plantSourceMap[$psKey]['revenue'] += (float) $row['revenue'];
                $plantSourceMap[$psKey]['total_cost'] += (float) $row['total_cost'];
                $plantSourceMap[$psKey]['sub_profit'] += (float) $row['sub_profit'];
            }
        }

        $byArea = array_map(function (array $row) use ($totalRevenue): array {
            $rev = round($row['revenue'], 2);

            return [
                ...$row,
                'revenue' => $rev,
                'profit' => round($row['profit'], 2),
                'sourcing_spend' => round($row['sourcing_spend'], 2),
                'revenue_share_pct' => $totalRevenue > 0 ? round(($rev / $totalRevenue) * 100, 1) : 0.0,
            ];
        }, array_values($areaMap));

        usort($byArea, function (array $a, array $b): int {
            $revCmp = $b['revenue'] <=> $a['revenue'];

            return $revCmp !== 0 ? $revCmp : ($b['trip_count'] <=> $a['trip_count']);
        });

        usort($tripSummaries, function (array $a, array $b): int {
            $d = strcmp((string) $b['delivery_date'], (string) $a['delivery_date']);

            return $d !== 0 ? $d : ($b['id'] <=> $a['id']);
        });

        ksort($dailyBuckets);
        ksort($monthlyBuckets);
        ksort($yearlyBuckets);

        $roundTripRow = function (array $row): array {
            $row['revenue'] = round($row['revenue'], 2);
            $row['profit'] = round($row['profit'], 2);
            $row['sourcing_spend'] = round($row['sourcing_spend'], 2);

            return $row;
        };

        $dailyTrend = array_values(array_map($roundTripRow, $dailyBuckets));
        $weeklyBuckets = [];
        foreach ($dailyTrend as $day) {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $day['date']);
            if ($date === false) {
                continue;
            }
            $weekStart = $date->startOfWeek(CarbonInterface::MONDAY);
            $weekEnd = $date->endOfWeek(CarbonInterface::SUNDAY);
            $weekKey = $weekStart->toDateString();
            if (! isset($weeklyBuckets[$weekKey])) {
                $weeklyBuckets[$weekKey] = [
                    'week' => $weekStart->format('o-\WW'),
                    'week_start' => $weekKey,
                    'week_end' => $weekEnd->toDateString(),
                    'label' => $weekStart->format('M j').' – '.$weekEnd->format('M j, Y'),
                    'short_label' => $weekStart->format('M j'),
                    'trip_count' => 0,
                    'completed_count' => 0,
                    'order_count' => 0,
                    'plants_count' => 0,
                    'revenue' => 0.0,
                    'profit' => 0.0,
                    'sourcing_spend' => 0.0,
                ];
            }
            $weeklyBuckets[$weekKey]['trip_count'] += $day['trip_count'];
            $weeklyBuckets[$weekKey]['completed_count'] += $day['completed_count'];
            $weeklyBuckets[$weekKey]['order_count'] += $day['order_count'];
            $weeklyBuckets[$weekKey]['plants_count'] += $day['plants_count'];
            $weeklyBuckets[$weekKey]['revenue'] += $day['revenue'];
            $weeklyBuckets[$weekKey]['profit'] += $day['profit'];
            $weeklyBuckets[$weekKey]['sourcing_spend'] += $day['sourcing_spend'];
        }
        ksort($weeklyBuckets);

        $totalSourceRevenue = round((float) array_sum(array_column($sourceMap, 'revenue')), 2);
        $bySource = array_map(function (array $row) use ($totalSourceRevenue): array {
            $rev = round($row['revenue'], 2);
            $cost = round($row['cost'], 2);
            $subProfit = round($rev - $cost, 2);

            return [
                'source_key' => $row['source_key'],
                'supplier_id' => $row['supplier_id'],
                'source_name' => $row['source_name'],
                'is_own' => $row['is_own'],
                'trip_count' => count($row['trip_ids']),
                'plants_count' => (int) $row['plants_count'],
                'revenue' => $rev,
                'cost' => $cost,
                'sub_profit' => $subProfit,
                'margin_pct' => $rev > 0 ? round(($subProfit / $rev) * 100, 1) : 0.0,
                'revenue_share_pct' => $totalSourceRevenue > 0 ? round(($rev / $totalSourceRevenue) * 100, 1) : 0.0,
            ];
        }, array_values($sourceMap));

        usort($bySource, function (array $a, array $b): int {
            $ownCmp = ($b['is_own'] ? 1 : 0) <=> ($a['is_own'] ? 1 : 0);
            if ($ownCmp !== 0) {
                return $ownCmp;
            }

            return $b['revenue'] <=> $a['revenue'];
        });

        $plantRevenueBySource = array_map(function (array $row): array {
            $qty = (int) $row['qty'];
            $rev = round($row['revenue'], 2);
            $cost = round($row['total_cost'], 2);
            $subProfit = round($rev - $cost, 2);

            return [
                'plant_id' => $row['plant_id'],
                'plant_name' => $row['plant_name'],
                'source_key' => $row['source_key'],
                'supplier_id' => $row['supplier_id'],
                'source_name' => $row['source_name'],
                'is_own' => $row['is_own'],
                'trip_count' => count($row['trip_ids']),
                'qty' => $qty,
                'avg_unit_price' => $qty > 0 ? round($rev / $qty, 2) : 0.0,
                'revenue' => $rev,
                'total_cost' => $cost,
                'sub_profit' => $subProfit,
                'margin_pct' => $rev > 0 ? round(($subProfit / $rev) * 100, 1) : 0.0,
            ];
        }, array_values($plantSourceMap));

        usort($plantRevenueBySource, function (array $a, array $b): int {
            $revCmp = $b['revenue'] <=> $a['revenue'];
            if ($revCmp !== 0) {
                return $revCmp;
            }

            return strnatcasecmp($a['plant_name'], $b['plant_name']);
        });

        return [
            'summary' => [
                'total_trips' => $totalTrips,
                'completed_trips' => $completedTrips,
                'scheduled_trips' => $scheduledTrips,
                'completion_rate_pct' => $totalTrips > 0 ? round(($completedTrips / $totalTrips) * 100, 1) : 0.0,
                'total_orders' => $totalOrders,
                'total_plants' => $totalPlants,
                'avg_orders_per_trip' => $totalTrips > 0 ? round($totalOrders / $totalTrips, 1) : 0.0,
                'avg_plants_per_trip' => $totalTrips > 0 ? round($totalPlants / $totalTrips, 1) : 0.0,
                'total_revenue' => round($totalRevenue, 2),
                'total_profit' => round($totalProfit, 2),
                'total_driver_fees' => round($totalDriverFees, 2),
                'total_other_expenses' => round($totalOtherExpenses, 2),
                'total_delivery_costs' => round($totalDeliveryCosts, 2),
                'total_sourcing_spend' => round($totalSourcingSpend, 2),
                'own_stock_plants' => $ownStockPlants,
                'sourced_plants' => $sourcedPlantsTotal,
                'own_stock_pct' => $totalPlants > 0 ? round(($ownStockPlants / $totalPlants) * 100, 1) : 0.0,
                'sourced_pct' => $totalPlants > 0 ? round(($sourcedPlantsTotal / $totalPlants) * 100, 1) : 0.0,
            ],
            'trends' => [
                'daily' => $dailyTrend,
                'weekly' => array_values(array_map($roundTripRow, $weeklyBuckets)),
                'monthly' => array_values(array_map($roundTripRow, $monthlyBuckets)),
                'yearly' => array_values(array_map($roundTripRow, $yearlyBuckets)),
            ],
            'byArea' => $byArea,
            'bySource' => $bySource,
            'plantRevenueBySource' => $plantRevenueBySource,
            'recentTrips' => array_slice($tripSummaries, 0, 15),
        ];
    }

    /**
     * Build Nursery vs. Delivery plant loss analytics for the Reports > Plant Losses tab.
     *
     * @return array<string, mixed>
     */
    private function buildPlantLossAnalytics(string $dateFrom = '', string $dateTo = ''): array
    {
        $losses = PlantLoss::query()
            ->with([
                'user:id,name',
                'delivery:id,delivery_date,area,status',
                'items.plant.classification',
            ])
            ->when($dateFrom !== '', fn ($q) => $q->where('lost_at', '>=', $dateFrom))
            ->when($dateTo !== '', fn ($q) => $q->where('lost_at', '<=', $dateTo))
            ->orderByDesc('lost_at')
            ->orderByDesc('id')
            ->get();

        $nurseryUnits = 0;
        $nurseryCost = 0.0;
        $deliveryUnits = 0;
        $deliveryCost = 0.0;
        $plantAgg = [];

        foreach ($losses as $loss) {
            if ($loss->location === 'delivery') {
                $deliveryUnits += (int) $loss->total_units;
                $deliveryCost += (float) $loss->total_cost;
            } else {
                $nurseryUnits += (int) $loss->total_units;
                $nurseryCost += (float) $loss->total_cost;
            }

            /** @var PlantLossItem $item */
            foreach ($loss->items as $item) {
                $pid = (int) $item->plant_id;
                if (! isset($plantAgg[$pid])) {
                    $plantAgg[$pid] = [
                        'plant_id' => $pid,
                        'plant_name' => $item->plant?->name ?? "Plant #{$pid}",
                        'plant_size' => $item->plant?->size,
                        'classification' => $item->plant?->classification?->name ?? 'Uncategorized',
                        'nursery_units' => 0,
                        'delivery_units' => 0,
                        'total_units' => 0,
                        'total_cost' => 0.0,
                    ];
                }
                $qty = (int) $item->quantity;
                if ($loss->location === 'delivery') {
                    $plantAgg[$pid]['delivery_units'] += $qty;
                } else {
                    $plantAgg[$pid]['nursery_units'] += $qty;
                }
                $plantAgg[$pid]['total_units'] += $qty;
                $plantAgg[$pid]['total_cost'] += (float) $item->line_total;
            }
        }

        $totalUnits = $nurseryUnits + $deliveryUnits;
        $totalCost = round($nurseryCost + $deliveryCost, 2);

        $topPlants = array_values($plantAgg);
        foreach ($topPlants as &$row) {
            $row['total_cost'] = round($row['total_cost'], 2);
        }
        unset($row);

        usort($topPlants, function (array $a, array $b): int {
            $costCmp = $b['total_cost'] <=> $a['total_cost'];

            return $costCmp !== 0 ? $costCmp : ($b['total_units'] <=> $a['total_units']);
        });
        $topPlants = array_slice($topPlants, 0, 15);

        $byLocation = [
            [
                'location' => 'nursery',
                'label' => 'Nursery',
                'units' => $nurseryUnits,
                'cost' => round($nurseryCost, 2),
                'share_pct' => $totalCost > 0 ? round(($nurseryCost / $totalCost) * 100, 1) : 0.0,
            ],
            [
                'location' => 'delivery',
                'label' => 'Delivery',
                'units' => $deliveryUnits,
                'cost' => round($deliveryCost, 2),
                'share_pct' => $totalCost > 0 ? round(($deliveryCost / $totalCost) * 100, 1) : 0.0,
            ],
        ];

        $recentLosses = $losses->take(50)->map(fn (PlantLoss $loss): array => [
            'id' => $loss->id,
            'lost_at' => $loss->lost_at,
            'location' => $loss->location,
            'delivery_label' => $loss->delivery
                ? "Trip #{$loss->delivery->id} · {$loss->delivery->area}"
                : null,
            'recorded_by' => $loss->user?->name,
            'stock_applied' => (bool) $loss->stock_applied,
            'total_units' => (int) $loss->total_units,
            'total_cost' => round((float) $loss->total_cost, 2),
            'notes' => $loss->notes,
            'items_summary' => $loss->items
                ->map(fn (PlantLossItem $i) => "{$i->quantity}× ".($i->plant?->name ?? "Plant #{$i->plant_id}"))
                ->implode(', '),
        ])->values()->all();

        return [
            'summary' => [
                'total_records' => $losses->count(),
                'total_units' => $totalUnits,
                'total_cost' => $totalCost,
                'nursery_units' => $nurseryUnits,
                'nursery_cost' => round($nurseryCost, 2),
                'delivery_units' => $deliveryUnits,
                'delivery_cost' => round($deliveryCost, 2),
            ],
            'byLocation' => $byLocation,
            'topPlants' => $topPlants,
            'recentLosses' => $recentLosses,
        ];
    }
}

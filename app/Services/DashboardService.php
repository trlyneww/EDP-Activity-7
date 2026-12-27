<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Plant;
use Illuminate\Support\Facades\DB;

class DashboardService
{
    public const VALID_STATUSES = [
        'delivered',
        'partially_delivered',
        'will_order',
        'waiting_delivery',
        'will_pickup',
        'cancelled',
    ];

    public function __construct(private readonly ReportService $reportService)
    {
    }

    public function getAnalytics(?string $statusFilter = null): array
    {
        $status = in_array($statusFilter, self::VALID_STATUSES, true) ? $statusFilter : 'delivered';

        $isRealized = $status === 'delivered';
        $effectiveStatuses = $isRealized ? ['delivered', 'partially_delivered'] : [$status];
        $qtyExpr = $this->reportService->effectiveQuantityExpr($status);
        $discountExpr = $this->reportService->effectiveDiscountExpr($status);
        $shippingExpr = $this->reportService->effectiveShippingFeeExpr($status);

        $orderQuery = DB::table('orders')->whereIn('status', $effectiveStatuses);

        $orderTotals = (clone $orderQuery)
            ->selectRaw('COUNT(*) as total_orders')
            ->selectRaw("COALESCE(SUM({$discountExpr}), 0) as total_discounts")
            ->selectRaw("COALESCE(SUM({$shippingExpr}), 0) as total_shipping_fees")
            ->selectRaw('COALESCE(SUM(COALESCE(commission_amount, 0) + COALESCE(secondary_commission_amount, 0)), 0) as total_commissions')
            ->first();

        $itemTotals = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('plants', 'plants.id', '=', 'order_items.plant_id')
            ->whereIn('orders.status', $effectiveStatuses)
            ->selectRaw("COALESCE(SUM({$qtyExpr}), 0) as total_items_qty")
            ->selectRaw("COUNT(CASE WHEN {$qtyExpr} > 0 THEN 1 END) as line_items_count")
            ->selectRaw("COALESCE(SUM({$qtyExpr} * COALESCE(order_items.unit_price, plants.price, 0)), 0) as gross_revenue")
            ->selectRaw("COALESCE(SUM({$qtyExpr} * COALESCE(order_items.cost_price, plants.cost_price, 0)), 0) as total_cost")
            ->first();

        $grossRevenue = (float) ($itemTotals->gross_revenue ?? 0);
        $totalDiscounts = (float) ($orderTotals->total_discounts ?? 0);
        $totalShippingFees = (float) ($orderTotals->total_shipping_fees ?? 0);
        $netRevenue = max(0.0, $grossRevenue - $totalDiscounts) + $totalShippingFees;
        $totalCost = (float) ($itemTotals->total_cost ?? 0);
        $totalCommissions = (float) ($orderTotals->total_commissions ?? 0);

        $deliveryTotals = $isRealized
            ? DB::table('deliveries')
                ->where('status', 'completed')
                ->selectRaw('COALESCE(SUM(COALESCE(driver_fee, 0)), 0) as total_driver_fees, COALESCE(SUM(COALESCE(other_expenses, 0)), 0) as total_other_expenses')
                ->first()
            : null;
        $totalDriverFees = (float) ($deliveryTotals->total_driver_fees ?? 0);
        $totalOtherExpenses = (float) ($deliveryTotals->total_other_expenses ?? 0);
        $totalDeliveryCosts = $totalDriverFees + $totalOtherExpenses;

        $totalGeneralExpenses = $isRealized
            ? (float) DB::table('expenses')->whereNull('delivery_id')->sum('amount')
            : 0.0;

        $lossTotalsByLoc = $isRealized
            ? DB::table('plant_losses')
                ->selectRaw('location, COALESCE(SUM(total_units), 0) as units, COALESCE(SUM(total_cost), 0) as cost')
                ->groupBy('location')
                ->get()
                ->keyBy('location')
            : collect();
        $totalDeliveryPlantLosses = (float) ($lossTotalsByLoc->get('delivery')->cost ?? 0);
        $totalDeliveryPlantLossUnits = (int) ($lossTotalsByLoc->get('delivery')->units ?? 0);
        $totalNurseryPlantLosses = (float) ($lossTotalsByLoc->get('nursery')->cost ?? 0);
        $totalNurseryPlantLossUnits = (int) ($lossTotalsByLoc->get('nursery')->units ?? 0);
        $totalPlantLosses = $totalDeliveryPlantLosses + $totalNurseryPlantLosses;

        $netProfit = $netRevenue - $totalCost - $totalCommissions - $totalDeliveryCosts - $totalGeneralExpenses - $totalDeliveryPlantLosses;

        $statusQtyExpr = "CASE WHEN orders.status = 'partially_delivered' THEN MAX(0, order_items.quantity - order_items.delivered_quantity) ELSE order_items.quantity END";
        $statusRows = DB::table('orders')
            ->leftJoin('order_items', 'orders.id', '=', 'order_items.order_id')
            ->leftJoin('plants', 'plants.id', '=', 'order_items.plant_id')
            ->selectRaw('orders.status')
            ->selectRaw('COUNT(DISTINCT orders.id) as order_count')
            ->selectRaw("COALESCE(SUM({$statusQtyExpr} * COALESCE(order_items.unit_price, plants.price, 0)), 0) as gross_revenue")
            ->groupBy('orders.status')
            ->get()
            ->keyBy('status');

        $remDiscExpr = $this->reportService->effectiveDiscountExpr('partially_delivered');
        $remShipExpr = $this->reportService->effectiveShippingFeeExpr('partially_delivered');
        $discountByStatus = DB::table('orders')
            ->selectRaw("status, COALESCE(SUM({$remDiscExpr}), 0) as discounts")
            ->groupBy('status')
            ->pluck('discounts', 'status');
        $shippingByStatus = DB::table('orders')
            ->selectRaw("status, COALESCE(SUM({$remShipExpr}), 0) as shipping_fees")
            ->groupBy('status')
            ->pluck('shipping_fees', 'status');

        $statusBreakdown = [];
        $pipelineValue = 0.0;
        $pendingOrdersCount = 0;
        foreach (self::VALID_STATUSES as $st) {
            $row = $statusRows->get($st);
            $gross = (float) ($row->gross_revenue ?? 0);
            $disc = (float) ($discountByStatus->get($st) ?? 0);
            $ship = (float) ($shippingByStatus->get($st) ?? 0);
            $net = round(max(0.0, $gross - $disc) + $ship, 2);
            $cnt = (int) ($row->order_count ?? 0);

            if (! in_array($st, ['delivered', 'cancelled'], true)) {
                $pipelineValue += $net;
                $pendingOrdersCount += $cnt;
            }

            $statusBreakdown[] = [
                'status' => $st,
                'order_count' => $cnt,
                'net_revenue' => $net,
            ];
        }

        $trends = $this->reportService->buildMultiPeriodTrends(
            function ($query, string $prefix = '') use ($effectiveStatuses): void {
                $col = $prefix !== '' ? "{$prefix}.status" : 'status';
                $query->whereIn($col, $effectiveStatuses);
            },
            $status,
        );

        $undatedOrdersCount = (clone $orderQuery)
            ->whereRaw("ordered_at NOT GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]*'")
            ->count();

        $topPlants = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('plants', 'plants.id', '=', 'order_items.plant_id')
            ->leftJoin('classifications', 'classifications.id', '=', 'plants.classification_id')
            ->whereIn('orders.status', $effectiveStatuses)
            ->selectRaw('plants.id, plants.name, plants.stock_quantity')
            ->selectRaw('classifications.name as classification')
            ->selectRaw("COALESCE(SUM({$qtyExpr}), 0) as units_sold")
            ->selectRaw("COALESCE(SUM({$qtyExpr} * COALESCE(order_items.unit_price, plants.price, 0)), 0) as revenue")
            ->groupBy('plants.id', 'plants.name', 'plants.stock_quantity', 'classifications.name')
            ->having('units_sold', '>', 0)
            ->orderByDesc('revenue')
            ->limit(5)
            ->get()
            ->map(fn ($r) => [
                'id' => (int) $r->id,
                'name' => $r->name,
                'classification' => $r->classification ?? 'Uncategorized',
                'stock_quantity' => (int) $r->stock_quantity,
                'units_sold' => (int) $r->units_sold,
                'revenue' => round((float) $r->revenue, 2),
            ])
            ->values()
            ->all();

        $primaryPersonnelRows = DB::table('orders')
            ->whereIn('status', $effectiveStatuses)
            ->whereNotNull('personnel_id')
            ->selectRaw('personnel_id as pid, COUNT(id) as order_count, COALESCE(SUM(COALESCE(commission_amount, 0)), 0) as commission_total')
            ->groupBy('personnel_id')
            ->get();

        $secondaryPersonnelRows = DB::table('orders')
            ->whereIn('status', $effectiveStatuses)
            ->whereNotNull('secondary_personnel_id')
            ->selectRaw('secondary_personnel_id as pid, COUNT(id) as order_count, COALESCE(SUM(COALESCE(secondary_commission_amount, 0)), 0) as commission_total')
            ->groupBy('secondary_personnel_id')
            ->get();

        $personnelAgg = [];
        foreach ($primaryPersonnelRows->concat($secondaryPersonnelRows) as $row) {
            $pid = (int) $row->pid;
            if (! isset($personnelAgg[$pid])) {
                $personnelAgg[$pid] = ['order_count' => 0, 'commission_total' => 0.0];
            }
            $personnelAgg[$pid]['order_count'] += (int) $row->order_count;
            $personnelAgg[$pid]['commission_total'] += (float) $row->commission_total;
        }

        $personnelNames = $personnelAgg !== []
            ? DB::table('personnel')
                ->whereIn('id', array_keys($personnelAgg))
                ->get(['id', 'first_name', 'last_name'])
                ->keyBy('id')
            : collect();

        $topPersonnel = collect($personnelAgg)
            ->map(function (array $stats, int $pid) use ($personnelNames): ?array {
                $person = $personnelNames->get($pid);
                if (! $person) {
                    return null;
                }

                return [
                    'id' => $pid,
                    'full_name' => trim($person->first_name.' '.$person->last_name),
                    'order_count' => (int) $stats['order_count'],
                    'commission_total' => round((float) $stats['commission_total'], 2),
                ];
            })
            ->filter()
            ->sort(function (array $a, array $b): int {
                $commCmp = $b['commission_total'] <=> $a['commission_total'];

                return $commCmp !== 0 ? $commCmp : ($b['order_count'] <=> $a['order_count']);
            })
            ->take(5)
            ->values()
            ->all();

        $lowStockPlants = Plant::query()
            ->with('classification:id,name')
            ->where('stock_quantity', '<=', 5)
            ->orderBy('stock_quantity')
            ->orderBy('name')
            ->limit(10)
            ->get()
            ->map(fn (Plant $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'classification' => $p->classification?->name ?? 'Uncategorized',
                'stock_quantity' => (int) $p->stock_quantity,
                'price' => (float) $p->price,
            ])
            ->values()
            ->all();

        return [
            'active_status' => $status,
            'is_realized_view' => $status === 'delivered',
            'kpis' => [
                'total_orders' => (int) ($orderTotals->total_orders ?? 0),
                'line_items_count' => (int) ($itemTotals->line_items_count ?? 0),
                'total_items_qty' => (int) ($itemTotals->total_items_qty ?? 0),
                'total_customers' => Customer::count(),
                'total_plants' => Plant::count(),
                'total_stock_units' => (int) Plant::sum('stock_quantity'),
                'low_stock_count' => Plant::where('stock_quantity', '<=', 5)->count(),
                'gross_revenue' => round($grossRevenue, 2),
                'total_discounts' => round($totalDiscounts, 2),
                'total_shipping_fees' => round($totalShippingFees, 2),
                'net_revenue' => round($netRevenue, 2),
                'total_cost' => round($totalCost, 2),
                'total_commissions' => round($totalCommissions, 2),
                'total_driver_fees' => round($totalDriverFees, 2),
                'total_other_expenses' => round($totalOtherExpenses, 2),
                'total_delivery_costs' => round($totalDeliveryCosts, 2),
                'total_general_expenses' => round($totalGeneralExpenses, 2),
                'total_delivery_plant_losses' => round($totalDeliveryPlantLosses, 2),
                'total_delivery_plant_loss_units' => $totalDeliveryPlantLossUnits,
                'total_nursery_plant_losses' => round($totalNurseryPlantLosses, 2),
                'total_nursery_plant_loss_units' => $totalNurseryPlantLossUnits,
                'total_plant_losses' => round($totalPlantLosses, 2),
                'net_profit' => round($netProfit, 2),
                'pipeline_value' => round($pipelineValue, 2),
                'pending_orders_count' => $pendingOrdersCount,
            ],
            'status_breakdown' => $statusBreakdown,
            'daily_trend' => $trends['daily_trend'],
            'weekly_trend' => $trends['weekly_trend'],
            'monthly_trend' => $trends['monthly_trend'],
            'yearly_trend' => $trends['yearly_trend'],
            'undated_orders_count' => $undatedOrdersCount,
            'top_plants' => $topPlants,
            'top_personnel' => $topPersonnel,
            'low_stock_plants' => $lowStockPlants,
        ];
    }
}

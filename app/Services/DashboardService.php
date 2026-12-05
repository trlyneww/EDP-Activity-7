<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Plant;
use Illuminate\Support\Facades\DB;

class DashboardService
{
    public const VALID_STATUSES = [
        'delivered',
        'will_order',
        'waiting_delivery',
        'will_pickup',
    ];

    public function getAnalytics(?string $statusFilter = null): array
    {
        $status = in_array($statusFilter, self::VALID_STATUSES, true) ? $statusFilter : 'delivered';

        $orderQuery = DB::table('orders');
        if ($status !== null) {
            $orderQuery->where('status', $status);
        }

        $orderTotals = (clone $orderQuery)
            ->selectRaw('COUNT(*) as total_orders')
            ->selectRaw('COALESCE(SUM(COALESCE(order_discount, 0)), 0) as total_discounts')
            ->selectRaw('COALESCE(SUM(COALESCE(commission_amount, 0)), 0) as total_commissions')
            ->first();

        $itemTotals = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('plants', 'plants.id', '=', 'order_items.plant_id')
            ->when($status !== null, fn ($q) => $q->where('orders.status', $status))
            ->selectRaw('COALESCE(SUM(order_items.quantity), 0) as total_items_qty')
            ->selectRaw('COUNT(*) as line_items_count')
            ->selectRaw('COALESCE(SUM(order_items.quantity * COALESCE(order_items.unit_price, plants.price, 0)), 0) as gross_revenue')
            ->selectRaw('COALESCE(SUM(order_items.quantity * COALESCE(order_items.cost_price, plants.cost_price, 0)), 0) as total_cost')
            ->first();

        $grossRevenue = (float) ($itemTotals->gross_revenue ?? 0);
        $totalDiscounts = (float) ($orderTotals->total_discounts ?? 0);
        $netRevenue = $grossRevenue - $totalDiscounts;
        $totalCost = (float) ($itemTotals->total_cost ?? 0);
        $totalCommissions = (float) ($orderTotals->total_commissions ?? 0);
        $netProfit = $netRevenue - $totalCost - $totalCommissions;

        $statusRows = DB::table('orders')
            ->leftJoin('order_items', 'orders.id', '=', 'order_items.order_id')
            ->leftJoin('plants', 'plants.id', '=', 'order_items.plant_id')
            ->selectRaw('orders.status')
            ->selectRaw('COUNT(DISTINCT orders.id) as order_count')
            ->selectRaw('COALESCE(SUM(order_items.quantity * COALESCE(order_items.unit_price, plants.price, 0)), 0) as gross_revenue')
            ->groupBy('orders.status')
            ->get()
            ->keyBy('status');

        $discountByStatus = DB::table('orders')
            ->selectRaw('status, COALESCE(SUM(COALESCE(order_discount, 0)), 0) as discounts')
            ->groupBy('status')
            ->pluck('discounts', 'status');

        $statusBreakdown = [];
        $pipelineValue = 0.0;
        $pendingOrdersCount = 0;
        foreach (self::VALID_STATUSES as $st) {
            $row = $statusRows->get($st);
            $gross = (float) ($row->gross_revenue ?? 0);
            $disc = (float) ($discountByStatus->get($st) ?? 0);
            $net = round($gross - $disc, 2);
            $cnt = (int) ($row->order_count ?? 0);

            if ($st !== 'delivered') {
                $pipelineValue += $net;
                $pendingOrdersCount += $cnt;
            }

            $statusBreakdown[] = [
                'status' => $st,
                'order_count' => $cnt,
                'net_revenue' => $net,
            ];
        }

        $monthlyOrderDiscounts = DB::table('orders')
            ->whereRaw("ordered_at GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]*'")
            ->when($status !== null, fn ($q) => $q->where('status', $status))
            ->selectRaw('substr(ordered_at, 1, 7) as month')
            ->selectRaw('COUNT(*) as order_count')
            ->selectRaw('COALESCE(SUM(COALESCE(order_discount, 0)), 0) as discounts')
            ->selectRaw('COALESCE(SUM(COALESCE(commission_amount, 0)), 0) as commissions')
            ->groupBy('month')
            ->orderBy('month')
            ->get()
            ->keyBy('month');

        $monthlyItemStats = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('plants', 'plants.id', '=', 'order_items.plant_id')
            ->whereRaw("orders.ordered_at GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]*'")
            ->when($status !== null, fn ($q) => $q->where('orders.status', $status))
            ->selectRaw('substr(orders.ordered_at, 1, 7) as month')
            ->selectRaw('COALESCE(SUM(order_items.quantity * COALESCE(order_items.unit_price, plants.price, 0)), 0) as gross_revenue')
            ->selectRaw('COALESCE(SUM(order_items.quantity * COALESCE(order_items.cost_price, plants.cost_price, 0)), 0) as cost')
            ->groupBy('month')
            ->orderBy('month')
            ->get()
            ->keyBy('month');

        $monthlyTrend = [];
        foreach ($monthlyOrderDiscounts as $month => $ord) {
            $itemRow = $monthlyItemStats->get($month);
            $mGross = (float) ($itemRow->gross_revenue ?? 0);
            $mDisc = (float) ($ord->discounts ?? 0);
            $mNet = $mGross - $mDisc;
            $mCost = (float) ($itemRow->cost ?? 0);
            $mComm = (float) ($ord->commissions ?? 0);

            $monthlyTrend[] = [
                'month' => $month,
                'order_count' => (int) $ord->order_count,
                'revenue' => round($mNet, 2),
                'profit' => round($mNet - $mCost - $mComm, 2),
            ];
        }

        $undatedOrdersCount = (clone $orderQuery)
            ->whereRaw("ordered_at NOT GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]*'")
            ->count();

        $topPlants = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('plants', 'plants.id', '=', 'order_items.plant_id')
            ->leftJoin('classifications', 'classifications.id', '=', 'plants.classification_id')
            ->when($status !== null, fn ($q) => $q->where('orders.status', $status))
            ->selectRaw('plants.id, plants.name, plants.stock_quantity')
            ->selectRaw('classifications.name as classification')
            ->selectRaw('COALESCE(SUM(order_items.quantity), 0) as units_sold')
            ->selectRaw('COALESCE(SUM(order_items.quantity * COALESCE(order_items.unit_price, plants.price, 0)), 0) as revenue')
            ->groupBy('plants.id', 'plants.name', 'plants.stock_quantity', 'classifications.name')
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

        $topPersonnel = DB::table('orders')
            ->join('personnel', 'personnel.id', '=', 'orders.personnel_id')
            ->when($status !== null, fn ($q) => $q->where('orders.status', $status))
            ->selectRaw('personnel.id, personnel.first_name, personnel.last_name')
            ->selectRaw('COUNT(orders.id) as order_count')
            ->selectRaw('COALESCE(SUM(COALESCE(orders.commission_amount, 0)), 0) as commission_total')
            ->groupBy('personnel.id', 'personnel.first_name', 'personnel.last_name')
            ->orderByDesc('commission_total')
            ->orderByDesc('order_count')
            ->limit(5)
            ->get()
            ->map(fn ($r) => [
                'id' => (int) $r->id,
                'full_name' => trim($r->first_name.' '.$r->last_name),
                'order_count' => (int) $r->order_count,
                'commission_total' => round((float) $r->commission_total, 2),
            ])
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
                'net_revenue' => round($netRevenue, 2),
                'total_cost' => round($totalCost, 2),
                'total_commissions' => round($totalCommissions, 2),
                'net_profit' => round($netProfit, 2),
                'pipeline_value' => round($pipelineValue, 2),
                'pending_orders_count' => $pendingOrdersCount,
            ],
            'status_breakdown' => $statusBreakdown,
            'monthly_trend' => $monthlyTrend,
            'undated_orders_count' => $undatedOrdersCount,
            'top_plants' => $topPlants,
            'top_personnel' => $topPersonnel,
            'low_stock_plants' => $lowStockPlants,
        ];
    }
}

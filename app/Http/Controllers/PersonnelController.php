<?php

namespace App\Http\Controllers;

use App\Http\Requests\Personnel\SavePersonnelRequest;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Personnel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PersonnelController extends Controller
{
    public const STATUSES = ['active', 'inactive'];

    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', '');
        $role = (string) $request->query('role', '');
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));

        $allowedSorts = [
            'name', 'role', 'contact_no', 'status',
            'orders_count', 'trips_count', 'net_sales', 'commission_total', 'driver_fee_total', 'total_earnings',
        ];
        $rawSort = (string) $request->query('sort', 'total_earnings');
        $sort = in_array($rawSort, $allowedSorts, true) ? $rawSort : 'total_earnings';
        $dir = strtolower((string) $request->query('dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $deliveredOrders = Order::query()
            ->with(['items.plant:id,price,cost_price'])
            ->whereIn('status', ['delivered', 'partially_delivered'])
            ->when($dateFrom !== '' || $dateTo !== '', function ($q) use ($dateFrom, $dateTo): void {
                $q->whereRaw("ordered_at GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]*'");
                if ($dateFrom !== '') {
                    $q->where('ordered_at', '>=', $dateFrom);
                }
                if ($dateTo !== '') {
                    $q->where('ordered_at', '<=', $dateTo.' 23:59:59');
                }
            })
            ->get();

        $orderStatsByPerson = [];
        $totalAssignedOrders = 0;
        $totalCommissions = 0.0;

        $creditPerson = function (int $pid, float $net, float $orderProfit, float $comm) use (&$orderStatsByPerson, &$totalCommissions): void {
            if (! isset($orderStatsByPerson[$pid])) {
                $orderStatsByPerson[$pid] = [
                    'orders_count' => 0,
                    'net_sales' => 0.0,
                    'eligible_profit' => 0.0,
                    'commission_total' => 0.0,
                ];
            }
            $orderStatsByPerson[$pid]['orders_count']++;
            $orderStatsByPerson[$pid]['net_sales'] += $net;
            $orderStatsByPerson[$pid]['eligible_profit'] += $orderProfit;
            $orderStatsByPerson[$pid]['commission_total'] += $comm;
            $totalCommissions += $comm;
        };

        foreach ($deliveredOrders as $order) {
            if (! $order->personnel_id && ! $order->secondary_personnel_id) {
                continue;
            }
            $isPartial = $order->status === 'partially_delivered';

            $fullGross = (float) $order->items->sum(
                fn (OrderItem $i) => (float) ($i->unit_price ?? $i->plant?->price ?? 0) * (int) $i->quantity
            );
            $gross = (float) $order->items->sum(
                fn (OrderItem $i) => (float) ($i->unit_price ?? $i->plant?->price ?? 0) * ($isPartial ? (int) $i->delivered_quantity : (int) $i->quantity)
            );
            $cost = (float) $order->items->sum(
                fn (OrderItem $i) => (float) ($i->cost_price ?? $i->plant?->cost_price ?? 0) * ($isPartial ? (int) $i->delivered_quantity : (int) $i->quantity)
            );
            $disc = (float) ($order->order_discount ?? 0);
            $appliedDisc = $isPartial && $fullGross > 0 ? $disc * ($gross / $fullGross) : $disc;
            $ship = max(0.0, (float) ($order->shipping_fee ?? 0));
            $appliedShip = $isPartial && $fullGross > 0 ? $ship * ($gross / $fullGross) : $ship;
            $net = max(0.0, $gross - $appliedDisc) + $appliedShip;
            $orderProfit = max(0.0, $net - $cost);

            if ($order->personnel_id) {
                $creditPerson((int) $order->personnel_id, $net, $orderProfit, (float) ($order->commission_amount ?? 0));
            }
            if ($order->secondary_personnel_id && (int) $order->secondary_personnel_id !== (int) ($order->personnel_id ?? 0)) {
                $creditPerson((int) $order->secondary_personnel_id, $net, $orderProfit, (float) ($order->secondary_commission_amount ?? 0));
            }

            $totalAssignedOrders++;
        }

        $completedDeliveries = Delivery::query()
            ->where('status', 'completed')
            ->when($dateFrom !== '', fn ($q) => $q->where('delivery_date', '>=', $dateFrom))
            ->when($dateTo !== '', fn ($q) => $q->where('delivery_date', '<=', $dateTo))
            ->get(['id', 'personnel_id', 'driver_fee', 'other_expenses']);

        $tripStatsByPerson = [];
        $totalCompletedTrips = 0;
        $totalDriverFees = 0.0;

        foreach ($completedDeliveries as $trip) {
            if (! $trip->personnel_id) {
                continue;
            }
            $pid = (int) $trip->personnel_id;
            $fee = (float) ($trip->driver_fee ?? 0);
            if (! isset($tripStatsByPerson[$pid])) {
                $tripStatsByPerson[$pid] = [
                    'trips_count' => 0,
                    'driver_fee_total' => 0.0,
                ];
            }
            $tripStatsByPerson[$pid]['trips_count']++;
            $tripStatsByPerson[$pid]['driver_fee_total'] += $fee;

            $totalCompletedTrips++;
            $totalDriverFees += $fee;
        }

        $rows = Personnel::query()
            ->when($status !== '' && in_array($status, self::STATUSES, true), fn ($q) => $q->where('status', $status))
            ->when($role !== '' && in_array($role, Personnel::ROLES, true), fn ($q) => $q->where('role', $role))
            ->when($search !== '', function ($q) use ($search): void {
                $like = '%'.$search.'%';
                $q->where(function ($sub) use ($like): void {
                    $sub->where('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('contact_no', 'like', $like)
                        ->orWhere('email', 'like', $like);
                });
            })
            ->get()
            ->map(function (Personnel $p) use ($orderStatsByPerson, $tripStatsByPerson): array {
                $os = $orderStatsByPerson[$p->id] ?? ['orders_count' => 0, 'net_sales' => 0.0, 'eligible_profit' => 0.0, 'commission_total' => 0.0];
                $ts = $tripStatsByPerson[$p->id] ?? ['trips_count' => 0, 'driver_fee_total' => 0.0];
                $commTotal = round($os['commission_total'], 2);
                $driverTotal = round($ts['driver_fee_total'], 2);

                return [
                    'id' => $p->id,
                    'first_name' => $p->first_name,
                    'last_name' => $p->last_name,
                    'full_name' => trim($p->first_name.' '.$p->last_name),
                    'role' => $p->role ?? 'sales_handler',
                    'default_commission_rate' => (float) ($p->default_commission_rate ?? 0.10),
                    'default_trip_fee' => round((float) ($p->default_trip_fee ?? 0), 2),
                    'contact_no' => $p->contact_no,
                    'email' => $p->email,
                    'address' => $p->address,
                    'status' => $p->status,
                    'orders_count' => (int) $os['orders_count'],
                    'trips_count' => (int) $ts['trips_count'],
                    'net_sales' => round(max(0.0, $os['net_sales']), 2),
                    'eligible_profit' => round(max(0.0, $os['eligible_profit']), 2),
                    'commission_total' => $commTotal,
                    'driver_fee_total' => $driverTotal,
                    'total_earnings' => round($commTotal + $driverTotal, 2),
                ];
            })
            ->sort(function (array $a, array $b) use ($sort, $dir): int {
                $cmp = match ($sort) {
                    'name' => strcmp($a['full_name'], $b['full_name']),
                    'role' => strcmp($a['role'], $b['role']),
                    'contact_no' => strcmp((string) ($a['contact_no'] ?? ''), (string) ($b['contact_no'] ?? '')),
                    'status' => strcmp($a['status'], $b['status']),
                    'orders_count' => $a['orders_count'] <=> $b['orders_count'],
                    'trips_count' => $a['trips_count'] <=> $b['trips_count'],
                    'net_sales' => $a['net_sales'] <=> $b['net_sales'],
                    'commission_total' => $a['commission_total'] <=> $b['commission_total'],
                    'driver_fee_total' => $a['driver_fee_total'] <=> $b['driver_fee_total'],
                    default => $a['total_earnings'] <=> $b['total_earnings'],
                };

                if ($cmp !== 0) {
                    return $dir === 'asc' ? $cmp : -$cmp;
                }

                return strcmp($a['full_name'], $b['full_name']);
            })
            ->values();

        $summary = [
            'total_personnel' => Personnel::count(),
            'active_personnel' => Personnel::where('status', 'active')->count(),
            'total_assigned_orders' => $totalAssignedOrders,
            'total_completed_trips' => $totalCompletedTrips,
            'total_commissions' => round($totalCommissions, 2),
            'total_driver_fees' => round($totalDriverFees, 2),
            'total_earnings' => round($totalCommissions + $totalDriverFees, 2),
        ];

        return Inertia::render('Personnel/Index', [
            'personnel' => $rows,
            'summary' => $summary,
            'roles' => Personnel::ROLES,
            'filters' => [
                'search' => $search,
                'status' => $status,
                'role' => $role,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'sort' => $sort,
                'dir' => $dir,
            ],
        ]);
    }

    public function show(Request $request, Personnel $personnel): Response
    {
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));

        $profileData = $this->buildProfileData($personnel, $dateFrom, $dateTo);

        return Inertia::render('Personnel/Show', [
            ...$profileData,
            'roles' => Personnel::ROLES,
            'filters' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
        ]);
    }

    public function exportCsv(Request $request, Personnel $personnel): HttpResponse
    {
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));

        $data = $this->buildProfileData($personnel, $dateFrom, $dateTo);
        $fullName = $data['person']['full_name'];
        $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '_', $fullName) ?: 'personnel');
        $fileName = "earnings_{$slug}_".now()->format('Ymd_His').'.csv';

        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, ['Personnel', $fullName]);
        fputcsv($handle, ['Role', $data['person']['role']]);
        fputcsv($handle, ['Date Filter', ($dateFrom !== '' || $dateTo !== '') ? trim("{$dateFrom} to {$dateTo}") : 'All Time']);
        fputcsv($handle, ['Sales Commissions (PHP)', number_format($data['summary']['commission_total'], 2, '.', '')]);
        fputcsv($handle, ['Driver Trip Fees (PHP)', number_format($data['summary']['driver_fee_total'], 2, '.', '')]);
        fputcsv($handle, ['Total Earnings (PHP)', number_format($data['summary']['total_earnings'], 2, '.', '')]);
        fputcsv($handle, []);

        fputcsv($handle, [
            'Type', 'Reference', 'Order / Trip Date', 'Completed Date', 'Customer / Route',
            'Assignment', 'Status', 'Net Sales (PHP)', 'Order Profit (PHP)', 'Rate (%)', 'Amount Earned (PHP)',
        ]);

        foreach ($data['commissionHistory'] as $row) {
            if (! $row['is_realized']) {
                continue;
            }
            fputcsv($handle, [
                'Commission',
                '#'.$row['order_id'],
                $row['ordered_at'],
                $row['delivered_at'] ?? '',
                $row['customer_name'],
                $row['assignment_role'] === 'secondary' ? '2nd Staff (Pick-up)' : 'Primary Handler',
                $row['status'],
                number_format($row['net_total'], 2, '.', ''),
                number_format($row['order_profit'], 2, '.', ''),
                number_format($row['commission_rate'] * 100, 1, '.', ''),
                number_format($row['commission_amount'], 2, '.', ''),
            ]);
        }

        foreach ($data['tripHistory'] as $trip) {
            if ($trip['status'] !== 'completed') {
                continue;
            }
            fputcsv($handle, [
                'Driver Fee',
                'Trip #'.$trip['id'],
                $trip['delivery_date'],
                $trip['delivery_date'],
                $trip['area'],
                'Driver',
                $trip['status'],
                '',
                '',
                '',
                number_format($trip['driver_fee'], 2, '.', ''),
            ]);
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.addslashes($fileName).'"',
        ]);
    }

    /**
     * Build complete earnings profile, commission history, trip history, and monthly breakdown for a staff member.
     *
     * @return array<string, mixed>
     */
    private function buildProfileData(Personnel $personnel, string $dateFrom, string $dateTo): array
    {
        $pid = (int) $personnel->id;
        $hasDateFilter = $dateFrom !== '' || $dateTo !== '';

        $allOrders = Order::query()
            ->where(function ($q) use ($pid): void {
                $q->where('personnel_id', $pid)
                    ->orWhere('secondary_personnel_id', $pid);
            })
            ->with([
                'customer:id,first_name,last_name,fb_name,contact_no,address',
                'personnel:id,first_name,last_name',
                'secondaryPersonnel:id,first_name,last_name',
                'items.plant:id,name,price,cost_price',
            ])
            ->orderByDesc('id')
            ->get();

        $allDeliveries = Delivery::query()
            ->where('personnel_id', $pid)
            ->where('status', '!=', 'cancelled')
            ->with([
                'orders:id,delivery_id',
                'deliveryOrderItems:id,delivery_id,order_id,quantity',
            ])
            ->orderByDesc('delivery_date')
            ->orderByDesc('id')
            ->get();

        $matchesOrderDate = static function (?string $orderedAt) use ($hasDateFilter, $dateFrom, $dateTo): bool {
            if (! $hasDateFilter) {
                return true;
            }
            $raw = trim((string) $orderedAt);
            if (! preg_match('/^\d{4}-\d{2}/', $raw)) {
                return false;
            }
            if ($dateFrom !== '' && $raw < $dateFrom) {
                return false;
            }
            if ($dateTo !== '' && $raw > $dateTo.' 23:59:59') {
                return false;
            }

            return true;
        };

        $matchesTripDate = static function (?string $deliveryDate) use ($hasDateFilter, $dateFrom, $dateTo): bool {
            if (! $hasDateFilter) {
                return true;
            }
            $raw = trim((string) $deliveryDate);
            if ($dateFrom !== '' && $raw < $dateFrom) {
                return false;
            }
            if ($dateTo !== '' && $raw > $dateTo) {
                return false;
            }

            return true;
        };

        $lifetimeOrdersCount = 0;
        $lifetimeCommission = 0.0;
        $lifetimeNetSales = 0.0;
        $lifetimeProfit = 0.0;

        $periodOrdersCount = 0;
        $periodPendingOrdersCount = 0;
        $periodCommission = 0.0;
        $periodProjectedCommission = 0.0;
        $periodNetSales = 0.0;
        $periodProfit = 0.0;

        $monthlyMap = [];
        $commissionHistory = [];

        foreach ($allOrders as $order) {
            $isPrimary = (int) ($order->personnel_id ?? 0) === $pid;
            $assignmentRole = $isPrimary ? 'primary' : 'secondary';
            $isRealized = in_array($order->status, ['delivered', 'partially_delivered'], true);
            $isPartial = $order->status === 'partially_delivered';
            $isPending = in_array($order->status, ['waiting_delivery', 'will_order', 'will_pickup'], true);

            $fullGross = (float) $order->items->sum(
                fn (OrderItem $i) => (float) ($i->unit_price ?? $i->plant?->price ?? 0) * (int) $i->quantity
            );
            $fullCost = (float) $order->items->sum(
                fn (OrderItem $i) => (float) ($i->cost_price ?? $i->plant?->cost_price ?? 0) * (int) $i->quantity
            );
            $gross = (float) $order->items->sum(
                fn (OrderItem $i) => (float) ($i->unit_price ?? $i->plant?->price ?? 0) * ($isPartial ? (int) $i->delivered_quantity : (int) $i->quantity)
            );
            $cost = (float) $order->items->sum(
                fn (OrderItem $i) => (float) ($i->cost_price ?? $i->plant?->cost_price ?? 0) * ($isPartial ? (int) $i->delivered_quantity : (int) $i->quantity)
            );
            $disc = (float) ($order->order_discount ?? 0);
            $appliedDisc = $isPartial && $fullGross > 0 ? $disc * ($gross / $fullGross) : $disc;
            $ship = max(0.0, (float) ($order->shipping_fee ?? 0));
            $appliedShip = $isPartial && $fullGross > 0 ? $ship * ($gross / $fullGross) : $ship;
            $net = max(0.0, $gross - $appliedDisc) + $appliedShip;
            $orderProfit = max(0.0, $net - $cost);

            $rate = $isPrimary
                ? (float) ($order->commission_rate ?? 0.0)
                : (float) ($order->secondary_commission_rate ?? 0.0);
            $earnedComm = $isRealized
                ? ($isPrimary ? (float) ($order->commission_amount ?? 0.0) : (float) ($order->secondary_commission_amount ?? 0.0))
                : 0.0;
            $projectedComm = $isPending ? round($orderProfit * $rate, 2) : 0.0;

            if ($isRealized) {
                $lifetimeOrdersCount++;
                $lifetimeCommission += $earnedComm;
                $lifetimeNetSales += $net;
                $lifetimeProfit += $orderProfit;
            }

            if (! $matchesOrderDate($order->ordered_at)) {
                continue;
            }

            if ($isRealized) {
                $periodOrdersCount++;
                $periodCommission += $earnedComm;
                $periodNetSales += $net;
                $periodProfit += $orderProfit;

                $monthKey = preg_match('/^(\d{4}-\d{2})/', trim((string) $order->ordered_at), $m) ? $m[1] : 'Undated';
                if (! isset($monthlyMap[$monthKey])) {
                    $monthlyMap[$monthKey] = [
                        'month' => $monthKey,
                        'orders_count' => 0,
                        'trips_count' => 0,
                        'net_sales' => 0.0,
                        'order_profit' => 0.0,
                        'commission_total' => 0.0,
                        'driver_fee_total' => 0.0,
                    ];
                }
                $monthlyMap[$monthKey]['orders_count']++;
                $monthlyMap[$monthKey]['net_sales'] += $net;
                $monthlyMap[$monthKey]['order_profit'] += $orderProfit;
                $monthlyMap[$monthKey]['commission_total'] += $earnedComm;
            } elseif ($isPending) {
                $periodPendingOrdersCount++;
                $periodProjectedCommission += $projectedComm;
            }

            $totalQty = (int) $order->items->sum('quantity');
            $deliveredQty = $order->status === 'delivered'
                ? $totalQty
                : ($isPartial ? (int) $order->items->sum('delivered_quantity') : 0);

            $fullNet = max(0.0, $fullGross - $disc) + $ship;
            $totalOrderComm = round((float) ($order->commission_amount ?? 0) + (float) ($order->secondary_commission_amount ?? 0), 2);
            $coStaffName = $isPrimary
                ? ($order->secondaryPersonnel ? trim($order->secondaryPersonnel->first_name.' '.$order->secondaryPersonnel->last_name) : null)
                : ($order->personnel ? trim($order->personnel->first_name.' '.$order->personnel->last_name) : null);

            $commissionHistory[] = [
                'order_id' => $order->id,
                'ordered_at' => $order->ordered_at,
                'delivered_at' => $order->delivered_at,
                'status' => $order->status,
                'is_realized' => $isRealized,
                'is_pending' => $isPending,
                'price_type' => $order->price_type,
                'customer_name' => $order->customer?->displayName() ?? 'Unknown Customer',
                'customer_address' => $order->customer?->address,
                'customer_contact' => $order->customer?->contact_no,
                'assignment_role' => $assignmentRole,
                'co_staff_name' => $coStaffName,
                'total_qty' => $totalQty,
                'delivered_qty' => $deliveredQty,
                'net_total' => round($net, 2),
                'total_cost' => round($cost, 2),
                'order_profit' => round($orderProfit, 2),
                'commission_rate' => $rate,
                'commission_amount' => round($earnedComm, 2),
                'projected_commission' => round($projectedComm, 2),
                'invoice_order' => [
                    'id' => $order->id,
                    'customer_name' => $order->customer?->displayName() ?? 'Unknown Customer',
                    'customer_address' => $order->customer?->address,
                    'customer_contact' => $order->customer?->contact_no,
                    'ordered_at' => $order->ordered_at,
                    'status' => $order->status,
                    'price_type' => $order->price_type,
                    'order_discount' => round($disc, 2),
                    'shipping_fee' => round($ship, 2),
                    'personnel_name' => $order->personnel ? trim($order->personnel->first_name.' '.$order->personnel->last_name) : null,
                    'secondary_personnel_name' => $order->secondaryPersonnel
                        ? trim($order->secondaryPersonnel->first_name.' '.$order->secondaryPersonnel->last_name)
                        : null,
                    'commission_amount' => round((float) ($order->commission_amount ?? 0), 2),
                    'secondary_commission_amount' => round((float) ($order->secondary_commission_amount ?? 0), 2),
                    'total_commission_amount' => $totalOrderComm,
                    'net_total' => round($fullNet, 2),
                    'total_cost' => round($fullCost, 2),
                    'net_profit' => round($fullNet - $fullCost - $totalOrderComm, 2),
                    'items' => $order->items->map(function (OrderItem $item): array {
                        $uPrice = (float) ($item->unit_price ?? $item->plant?->price ?? 0);
                        $qty = (int) $item->quantity;

                        return [
                            'id' => $item->id,
                            'plant_name' => $item->plant?->name ?? 'Unknown Plant',
                            'quantity' => $qty,
                            'unit_price' => $uPrice,
                            'item_discount' => round((float) ($item->item_discount ?? 0), 2),
                            'cost_price' => (float) ($item->cost_price ?? $item->plant?->cost_price ?? 0),
                            'line_total' => round($uPrice * $qty, 2),
                        ];
                    })->values()->all(),
                ],
            ];
        }

        $lifetimeTripsCount = 0;
        $lifetimeDriverFees = 0.0;
        $periodTripsCount = 0;
        $periodDriverFees = 0.0;
        $tripHistory = [];

        foreach ($allDeliveries as $trip) {
            $isCompleted = $trip->status === 'completed';
            $fee = (float) ($trip->driver_fee ?? 0.0);

            if ($isCompleted) {
                $lifetimeTripsCount++;
                $lifetimeDriverFees += $fee;
            }

            if (! $matchesTripDate($trip->delivery_date)) {
                continue;
            }

            if ($isCompleted) {
                $periodTripsCount++;
                $periodDriverFees += $fee;

                $monthKey = preg_match('/^(\d{4}-\d{2})/', trim((string) $trip->delivery_date), $m) ? $m[1] : 'Undated';
                if (! isset($monthlyMap[$monthKey])) {
                    $monthlyMap[$monthKey] = [
                        'month' => $monthKey,
                        'orders_count' => 0,
                        'trips_count' => 0,
                        'net_sales' => 0.0,
                        'order_profit' => 0.0,
                        'commission_total' => 0.0,
                        'driver_fee_total' => 0.0,
                    ];
                }
                $monthlyMap[$monthKey]['trips_count']++;
                $monthlyMap[$monthKey]['driver_fee_total'] += $fee;
            }

            $ordersCount = $trip->deliveryOrderItems->isNotEmpty()
                ? $trip->deliveryOrderItems->pluck('order_id')->unique()->count()
                : $trip->orders->count();
            $plantsCount = $trip->deliveryOrderItems->isNotEmpty()
                ? (int) $trip->deliveryOrderItems->sum('quantity')
                : 0;

            $tripHistory[] = [
                'id' => $trip->id,
                'delivery_date' => $trip->delivery_date,
                'area' => $trip->area,
                'status' => $trip->status,
                'orders_count' => $ordersCount,
                'plants_count' => $plantsCount,
                'driver_fee' => round($fee, 2),
                'other_expenses' => round((float) ($trip->other_expenses ?? 0), 2),
                'notes' => $trip->notes,
            ];
        }

        $monthlyBreakdown = array_values(array_map(function (array $row): array {
            $comm = round($row['commission_total'], 2);
            $driver = round($row['driver_fee_total'], 2);

            return [
                'month' => $row['month'],
                'orders_count' => (int) $row['orders_count'],
                'trips_count' => (int) $row['trips_count'],
                'net_sales' => round($row['net_sales'], 2),
                'order_profit' => round($row['order_profit'], 2),
                'commission_total' => $comm,
                'driver_fee_total' => $driver,
                'total_earnings' => round($comm + $driver, 2),
            ];
        }, $monthlyMap));

        usort($monthlyBreakdown, function (array $a, array $b): int {
            if ($a['month'] === 'Undated') {
                return 1;
            }
            if ($b['month'] === 'Undated') {
                return -1;
            }

            return strcmp($b['month'], $a['month']);
        });

        $periodCommRounded = round($periodCommission, 2);
        $periodDriverRounded = round($periodDriverFees, 2);
        $lifetimeCommRounded = round($lifetimeCommission, 2);
        $lifetimeDriverRounded = round($lifetimeDriverFees, 2);

        return [
            'person' => [
                'id' => $personnel->id,
                'first_name' => $personnel->first_name,
                'last_name' => $personnel->last_name,
                'full_name' => trim($personnel->first_name.' '.$personnel->last_name),
                'role' => $personnel->role ?? 'sales_handler',
                'default_commission_rate' => (float) ($personnel->default_commission_rate ?? 0.10),
                'default_trip_fee' => round((float) ($personnel->default_trip_fee ?? 0), 2),
                'contact_no' => $personnel->contact_no,
                'email' => $personnel->email,
                'address' => $personnel->address,
                'status' => $personnel->status,
            ],
            'summary' => [
                'orders_count' => $periodOrdersCount,
                'pending_orders_count' => $periodPendingOrdersCount,
                'trips_count' => $periodTripsCount,
                'net_sales' => round($periodNetSales, 2),
                'eligible_profit' => round($periodProfit, 2),
                'commission_total' => $periodCommRounded,
                'projected_commission_total' => round($periodProjectedCommission, 2),
                'driver_fee_total' => $periodDriverRounded,
                'total_earnings' => round($periodCommRounded + $periodDriverRounded, 2),
            ],
            'lifetime' => [
                'orders_count' => $lifetimeOrdersCount,
                'trips_count' => $lifetimeTripsCount,
                'net_sales' => round($lifetimeNetSales, 2),
                'eligible_profit' => round($lifetimeProfit, 2),
                'commission_total' => $lifetimeCommRounded,
                'driver_fee_total' => $lifetimeDriverRounded,
                'total_earnings' => round($lifetimeCommRounded + $lifetimeDriverRounded, 2),
            ],
            'monthlyBreakdown' => $monthlyBreakdown,
            'commissionHistory' => $commissionHistory,
            'tripHistory' => $tripHistory,
        ];
    }

    public function store(SavePersonnelRequest $request): RedirectResponse
    {
        $person = Personnel::create($this->normalizeRoleDefaults($request->validated()));

        return back()->with('success', "Personnel '{$person->first_name} {$person->last_name}' added.");
    }

    public function update(SavePersonnelRequest $request, Personnel $personnel): RedirectResponse
    {
        $personnel->update($this->normalizeRoleDefaults($request->validated(), $personnel));

        return back()->with('success', 'Personnel record updated.');
    }

    public function updateRate(Request $request, Personnel $personnel): RedirectResponse
    {
        $validated = $request->validate([
            'default_commission_rate' => ['required', 'numeric', 'min:0', 'max:1'],
        ]);

        $personnel->update([
            'default_commission_rate' => round((float) $validated['default_commission_rate'], 4),
        ]);

        $pct = round((float) $validated['default_commission_rate'] * 100, 1);
        $name = trim($personnel->first_name.' '.$personnel->last_name);

        return back()->with('success', "Default commission rate for '{$name}' set to {$pct}%.");
    }

    private function normalizeRoleDefaults(array $validated, ?Personnel $existing = null): array
    {
        $role = (string) ($validated['role'] ?? $existing?->role ?? 'sales_handler');
        $validated['role'] = $role;

        if (! array_key_exists('default_commission_rate', $validated) || $validated['default_commission_rate'] === null) {
            $validated['default_commission_rate'] = match ($role) {
                'sales_handler' => $existing ? (float) $existing->default_commission_rate : 0.10,
                default => 0.0,
            };
        }

        if (! array_key_exists('default_trip_fee', $validated) || $validated['default_trip_fee'] === null) {
            $validated['default_trip_fee'] = match ($role) {
                'driver' => $existing && (float) $existing->default_trip_fee > 0
                    ? (float) $existing->default_trip_fee
                    : Personnel::DEFAULT_DRIVER_TRIP_FEE,
                default => 0.0,
            };
        }

        return $validated;
    }

    public function updateStatus(Request $request, Personnel $personnel): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(self::STATUSES)],
        ]);

        $personnel->update(['status' => $validated['status']]);
        $name = trim($personnel->first_name.' '.$personnel->last_name);

        return back()->with('success', "Status for '{$name}' updated.");
    }

    public function destroy(Personnel $personnel): RedirectResponse
    {
        $name = trim($personnel->first_name.' '.$personnel->last_name);
        $personnel->delete();

        return back()->with('success', "Personnel '{$name}' removed (historical orders preserved).");
    }
}

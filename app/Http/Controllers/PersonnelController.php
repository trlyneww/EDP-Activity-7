<?php

namespace App\Http\Controllers;

use App\Http\Requests\Personnel\SavePersonnelRequest;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Personnel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
            ->with(['items.plant:id,price,cost_price', 'delivery.orders.items.plant:id,price,cost_price'])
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

        // Precompute trip gross profit per completed delivery so order profit-after-delivery matches commission logic
        $tripGrossProfitMap = [];
        $orderStatsByPerson = [];
        $totalAssignedOrders = 0;
        $totalCommissions = 0.0;

        foreach ($deliveredOrders as $order) {
            if (! $order->personnel_id) {
                continue;
            }
            $pid = (int) $order->personnel_id;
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
            $net = max(0.0, $gross - $appliedDisc);
            $gp = max(0.0, $net - $cost);

            $deliveryShare = 0.0;
            if ($order->delivery_id && $order->delivery) {
                $dId = (int) $order->delivery_id;
                $tripDeliveryCost = max(0.0, (float) $order->delivery->driver_fee + (float) $order->delivery->other_expenses);
                if ($tripDeliveryCost > 0.0) {
                    if (! array_key_exists($dId, $tripGrossProfitMap)) {
                        $tGp = 0.0;
                        foreach ($order->delivery->orders as $dOrd) {
                            $dG = (float) $dOrd->items->sum(
                                fn (OrderItem $i) => (float) ($i->unit_price ?? $i->plant?->price ?? 0) * (int) $i->quantity
                            );
                            $dC = (float) $dOrd->items->sum(
                                fn (OrderItem $i) => (float) ($i->cost_price ?? $i->plant?->cost_price ?? 0) * (int) $i->quantity
                            );
                            $dN = max(0.0, $dG - (float) ($dOrd->order_discount ?? 0));
                            $tGp += max(0.0, $dN - $dC);
                        }
                        $tripGrossProfitMap[$dId] = $tGp;
                    }
                    $tGp = $tripGrossProfitMap[$dId];
                    if ($tGp > 0.0 && $gp > 0.0) {
                        $deliveryShare = $tripDeliveryCost * ($gp / $tGp);
                    }
                }
            }

            $eligibleProfit = max(0.0, $gp - $deliveryShare);
            $comm = (float) ($order->commission_amount ?? 0);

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
            $orderStatsByPerson[$pid]['eligible_profit'] += $eligibleProfit;
            $orderStatsByPerson[$pid]['commission_total'] += $comm;

            $totalAssignedOrders++;
            $totalCommissions += $comm;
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

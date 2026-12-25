<?php

namespace App\Services;

use App\Models\Delivery;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Personnel;
use App\Models\PersonnelPayout;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PersonnelIncomeService
{
    public const STATUSES = ['active', 'inactive'];

    /**
     * Resolve the effective earning date for a realized order:
     * delivered_at (when valid YYYY-MM...) -> ordered_at (when valid YYYY-MM...) -> 'Undated'.
     */
    public function resolveOrderEarnedDate(Order $order): string
    {
        $delivered = trim((string) ($order->delivered_at ?? ''));
        if (preg_match('/^\d{4}-\d{2}/', $delivered) === 1) {
            return strlen($delivered) >= 10 ? substr($delivered, 0, 10) : $delivered;
        }

        $ordered = trim((string) ($order->ordered_at ?? ''));
        if (preg_match('/^\d{4}-\d{2}/', $ordered) === 1) {
            return strlen($ordered) >= 10 ? substr($ordered, 0, 10) : $ordered;
        }

        return 'Undated';
    }

    /**
     * Compute realized order metrics and plant-by-plant math items for an order.
     *
     * @return array<string, mixed>
     */
    public function computeOrderBreakdown(Order $order): array
    {
        $isPartial = $order->status === 'partially_delivered';

        $fullGross = 0.0;
        $fullCost = 0.0;
        $grossSales = 0.0;
        $totalCost = 0.0;
        $totalQty = 0;
        $deliveredQty = 0;
        $mathItems = [];

        foreach ($order->items as $item) {
            $unitPrice = (float) ($item->unit_price ?? $item->plant?->price ?? 0);
            $itemDiscount = max(0.0, (float) ($item->item_discount ?? 0));
            $baseUnitPrice = round($unitPrice + $itemDiscount, 2);
            $costPrice = (float) ($item->cost_price ?? $item->plant?->cost_price ?? 0);
            $qty = (int) $item->quantity;
            $effQty = $isPartial ? max(0, min($qty, (int) $item->delivered_quantity)) : $qty;
            $delivQty = $order->status === 'delivered' ? $qty : ($isPartial ? $effQty : 0);

            $lineSales = round($unitPrice * $effQty, 2);
            $lineCost = round($costPrice * $effQty, 2);
            $lineProfit = round($lineSales - $lineCost, 2);

            $fullGross += $unitPrice * $qty;
            $fullCost += $costPrice * $qty;
            $grossSales += $unitPrice * $effQty;
            $totalCost += $costPrice * $effQty;
            $totalQty += $qty;
            $deliveredQty += $delivQty;

            $mathItems[] = [
                'id' => (int) $item->id,
                'plant_name' => $item->plant?->name ?? 'Unknown Plant',
                'quantity' => $qty,
                'effective_qty' => $effQty,
                'base_unit_price' => $baseUnitPrice,
                'item_discount' => round($itemDiscount, 2),
                'unit_price' => round($unitPrice, 2),
                'cost_price' => round($costPrice, 2),
                'line_sales' => $lineSales,
                'line_cost' => $lineCost,
                'line_profit' => $lineProfit,
            ];
        }

        $disc = max(0.0, (float) ($order->order_discount ?? 0));
        $appliedDisc = $isPartial && $fullGross > 0 ? $disc * ($grossSales / $fullGross) : $disc;
        $ship = max(0.0, (float) ($order->shipping_fee ?? 0));
        $appliedShip = $isPartial && $fullGross > 0 ? $ship * ($grossSales / $fullGross) : $ship;

        $netTotal = max(0.0, $grossSales - $appliedDisc) + $appliedShip;
        $orderProfit = max(0.0, $netTotal - $totalCost);
        $fullNet = max(0.0, $fullGross - $disc) + $ship;

        return [
            'gross_sales' => round($grossSales, 2),
            'applied_discount' => round($appliedDisc, 2),
            'applied_shipping' => round($appliedShip, 2),
            'net_total' => round($netTotal, 2),
            'total_cost' => round($totalCost, 2),
            'order_profit' => round($orderProfit, 2),
            'full_gross' => round($fullGross, 2),
            'full_cost' => round($fullCost, 2),
            'full_net' => round($fullNet, 2),
            'total_qty' => $totalQty,
            'delivered_qty' => $deliveredQty,
            'math_items' => $mathItems,
        ];
    }

    /**
     * Compute all-time earnings, paid amounts, and unpaid balances per personnel ID.
     *
     * @return array<int, array<string, float>>
     */
    public function getAllTimeBalances(?int $personnelId = null): array
    {
        $balances = [];
        $ensure = static function (int $pid) use (&$balances): void {
            if (! isset($balances[$pid])) {
                $balances[$pid] = [
                    'primary_commission' => 0.0,
                    'secondary_commission' => 0.0,
                    'commission_total' => 0.0,
                    'driver_fee_total' => 0.0,
                    'total_earnings' => 0.0,
                    'total_paid' => 0.0,
                    'raw_unpaid_balance' => 0.0,
                    'unpaid_balance' => 0.0,
                ];
            }
        };

        $ordersQuery = Order::query()
            ->whereIn('status', ['delivered', 'partially_delivered'])
            ->select(['id', 'personnel_id', 'secondary_personnel_id', 'commission_amount', 'secondary_commission_amount']);

        if ($personnelId !== null) {
            $ordersQuery->where(function ($q) use ($personnelId): void {
                $q->where('personnel_id', $personnelId)
                    ->orWhere('secondary_personnel_id', $personnelId);
            });
        } else {
            $ordersQuery->where(function ($q): void {
                $q->whereNotNull('personnel_id')
                    ->orWhereNotNull('secondary_personnel_id');
            });
        }

        foreach ($ordersQuery->get() as $order) {
            $pid = $order->personnel_id ? (int) $order->personnel_id : null;
            $spid = $order->secondary_personnel_id ? (int) $order->secondary_personnel_id : null;

            if ($pid !== null && ($personnelId === null || $pid === $personnelId)) {
                $ensure($pid);
                $balances[$pid]['primary_commission'] += (float) ($order->commission_amount ?? 0);
            }
            if ($spid !== null && $spid !== $pid && ($personnelId === null || $spid === $personnelId)) {
                $ensure($spid);
                $balances[$spid]['secondary_commission'] += (float) ($order->secondary_commission_amount ?? 0);
            }
        }

        $tripsQuery = Delivery::query()
            ->where('status', 'completed')
            ->select(['id', 'personnel_id', 'driver_fee']);

        if ($personnelId !== null) {
            $tripsQuery->where('personnel_id', $personnelId);
        } else {
            $tripsQuery->whereNotNull('personnel_id');
        }

        foreach ($tripsQuery->get() as $trip) {
            $pid = (int) $trip->personnel_id;
            $ensure($pid);
            $balances[$pid]['driver_fee_total'] += (float) ($trip->driver_fee ?? 0);
        }

        $payoutRows = DB::table('personnel_payouts')
            ->when($personnelId !== null, fn ($q) => $q->where('personnel_id', $personnelId))
            ->selectRaw('personnel_id, COALESCE(SUM(amount), 0) as total_paid')
            ->groupBy('personnel_id')
            ->get();

        foreach ($payoutRows as $row) {
            $pid = (int) $row->personnel_id;
            $ensure($pid);
            $balances[$pid]['total_paid'] = (float) ($row->total_paid ?? 0);
        }

        foreach ($balances as $pid => $b) {
            $primary = round($b['primary_commission'], 2);
            $secondary = round($b['secondary_commission'], 2);
            $commTotal = round($primary + $secondary, 2);
            $driver = round($b['driver_fee_total'], 2);
            $earned = round($commTotal + $driver, 2);
            $paid = round($b['total_paid'], 2);
            $rawUnpaid = round($earned - $paid, 2);

            $balances[$pid] = [
                'primary_commission' => $primary,
                'secondary_commission' => $secondary,
                'commission_total' => $commTotal,
                'driver_fee_total' => $driver,
                'total_earnings' => $earned,
                'total_paid' => $paid,
                'raw_unpaid_balance' => $rawUnpaid,
                'unpaid_balance' => round(max(0.0, $rawUnpaid), 2),
            ];
        }

        return $balances;
    }

    /**
     * Compute available unpaid balance for a staff member when creating or editing a payout.
     */
    public function getAvailableBalanceForPayout(int $personnelId, ?int $excludePayoutId = null): float
    {
        $bal = $this->getAllTimeBalances($personnelId)[$personnelId] ?? null;
        $earned = (float) ($bal['total_earnings'] ?? 0.0);

        $paidQuery = PersonnelPayout::query()->where('personnel_id', $personnelId);
        if ($excludePayoutId !== null) {
            $paidQuery->where('id', '!=', $excludePayoutId);
        }
        $otherPaid = (float) $paidQuery->sum('amount');

        return round($earned - $otherPaid, 2);
    }

    public function recordPayout(array $data, ?int $userId = null): PersonnelPayout
    {
        return DB::transaction(function () use ($data, $userId): PersonnelPayout {
            $personnelId = (int) $data['personnel_id'];
            $amount = round((float) $data['amount'], 2);
            $available = $this->getAvailableBalanceForPayout($personnelId);

            if ($amount > $available + 0.005) {
                throw ValidationException::withMessages([
                    'amount' => 'Payout amount exceeds the current unpaid balance (PHP '.number_format(max(0.0, $available), 2).').',
                ]);
            }

            return PersonnelPayout::create([
                'personnel_id' => $personnelId,
                'user_id' => $userId,
                'payout_date' => (string) $data['payout_date'],
                'amount' => $amount,
                'notes' => isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
            ]);
        });
    }

    public function updatePayout(PersonnelPayout $payout, array $data): PersonnelPayout
    {
        return DB::transaction(function () use ($payout, $data): PersonnelPayout {
            $personnelId = (int) ($data['personnel_id'] ?? $payout->personnel_id);
            $amount = round((float) $data['amount'], 2);
            $available = $this->getAvailableBalanceForPayout($personnelId, $payout->id);

            if ($amount > $available + 0.005) {
                throw ValidationException::withMessages([
                    'amount' => 'Payout amount exceeds the current unpaid balance (PHP '.number_format(max(0.0, $available), 2).').',
                ]);
            }

            $payout->update([
                'personnel_id' => $personnelId,
                'payout_date' => (string) $data['payout_date'],
                'amount' => $amount,
                'notes' => isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
            ]);

            return $payout->fresh();
        });
    }

    public function deletePayout(PersonnelPayout $payout): void
    {
        DB::transaction(static function () use ($payout): void {
            $payout->delete();
        });
    }

    /**
     * Roll up dated earning events into daily, ISO weekly, monthly, and yearly 3-source trend arrays.
     *
     * @param  array<int, array{date: string, orders_count: int, trips_count: int, primary_commission: float, secondary_commission: float, driver_fee: float}>  $events
     * @return array{daily: array<int, array<string, mixed>>, weekly: array<int, array<string, mixed>>, monthly: array<int, array<string, mixed>>, yearly: array<int, array<string, mixed>>}
     */
    public function buildTrendsFromEvents(array $events): array
    {
        $daily = [];
        $monthly = [];
        $yearly = [];

        $initBucket = static fn (string $keyName, string $key): array => [
            $keyName => $key,
            'orders_count' => 0,
            'trips_count' => 0,
            'primary_commission' => 0.0,
            'secondary_commission' => 0.0,
            'driver_fee' => 0.0,
            'total_earnings' => 0.0,
        ];

        $addTo = static function (array &$map, string $keyName, string $key, array $ev) use ($initBucket): void {
            if (! isset($map[$key])) {
                $map[$key] = $initBucket($keyName, $key);
            }
            $map[$key]['orders_count'] += (int) ($ev['orders_count'] ?? 0);
            $map[$key]['trips_count'] += (int) ($ev['trips_count'] ?? 0);
            $map[$key]['primary_commission'] += (float) ($ev['primary_commission'] ?? 0);
            $map[$key]['secondary_commission'] += (float) ($ev['secondary_commission'] ?? 0);
            $map[$key]['driver_fee'] += (float) ($ev['driver_fee'] ?? 0);
        };

        foreach ($events as $ev) {
            $date = trim((string) ($ev['date'] ?? ''));
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1) {
                $addTo($daily, 'date', $date, $ev);
                $addTo($monthly, 'month', substr($date, 0, 7), $ev);
                $addTo($yearly, 'year', substr($date, 0, 4), $ev);
            } elseif (preg_match('/^\d{4}-\d{2}$/', $date) === 1) {
                $addTo($monthly, 'month', $date, $ev);
                $addTo($yearly, 'year', substr($date, 0, 4), $ev);
            }
        }

        ksort($daily);
        ksort($monthly);
        ksort($yearly);

        $finalize = static function (array $row): array {
            $p = round($row['primary_commission'], 2);
            $s = round($row['secondary_commission'], 2);
            $d = round($row['driver_fee'], 2);
            $row['primary_commission'] = $p;
            $row['secondary_commission'] = $s;
            $row['driver_fee'] = $d;
            $row['total_earnings'] = round($p + $s + $d, 2);

            return $row;
        };

        $dailyRows = array_values(array_map($finalize, $daily));

        $weekly = [];
        foreach ($dailyRows as $day) {
            $carbon = CarbonImmutable::createFromFormat('!Y-m-d', (string) $day['date']);
            if ($carbon === false) {
                continue;
            }
            $weekStart = $carbon->startOfWeek(CarbonInterface::MONDAY);
            $weekEnd = $carbon->endOfWeek(CarbonInterface::SUNDAY);
            $weekKey = $weekStart->toDateString();

            if (! isset($weekly[$weekKey])) {
                $weekly[$weekKey] = [
                    'week' => $weekStart->format('o-\WW'),
                    'week_start' => $weekKey,
                    'week_end' => $weekEnd->toDateString(),
                    'label' => $weekStart->format('M j').' – '.$weekEnd->format('M j, Y'),
                    'short_label' => $weekStart->format('M j'),
                    'orders_count' => 0,
                    'trips_count' => 0,
                    'primary_commission' => 0.0,
                    'secondary_commission' => 0.0,
                    'driver_fee' => 0.0,
                    'total_earnings' => 0.0,
                ];
            }

            $weekly[$weekKey]['orders_count'] += (int) $day['orders_count'];
            $weekly[$weekKey]['trips_count'] += (int) $day['trips_count'];
            $weekly[$weekKey]['primary_commission'] += (float) $day['primary_commission'];
            $weekly[$weekKey]['secondary_commission'] += (float) $day['secondary_commission'];
            $weekly[$weekKey]['driver_fee'] += (float) $day['driver_fee'];
        }
        ksort($weekly);

        return [
            'daily' => $dailyRows,
            'weekly' => array_values(array_map($finalize, $weekly)),
            'monthly' => array_values(array_map($finalize, $monthly)),
            'yearly' => array_values(array_map($finalize, $yearly)),
        ];
    }

    /**
     * Build data for the Personnel Index page (both "Staff & Balances" and "Income Breakdown" tabs).
     *
     * @param  array{search: string, status: string, role: string, date_from: string, date_to: string, sort: string, dir: string, breakdown_personnel_id: ?int}  $filters
     * @return array<string, mixed>
     */
    public function buildIndexData(array $filters): array
    {
        $search = $filters['search'];
        $status = $filters['status'];
        $role = $filters['role'];
        $dateFrom = $filters['date_from'];
        $dateTo = $filters['date_to'];
        $sort = $filters['sort'];
        $dir = $filters['dir'];
        $breakdownPersonnelId = $filters['breakdown_personnel_id'];
        $hasDateFilter = $dateFrom !== '' || $dateTo !== '';

        $allStaff = Personnel::query()
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();

        $allStaffById = $allStaff->keyBy('id');
        if ($breakdownPersonnelId !== null && ! $allStaffById->has($breakdownPersonnelId)) {
            $breakdownPersonnelId = null;
        }

        $allTimeBalances = $this->getAllTimeBalances();

        $deliveredOrders = Order::query()
            ->with([
                'customer:id,first_name,last_name,fb_name,contact_no,address',
                'personnel:id,first_name,last_name',
                'secondaryPersonnel:id,first_name,last_name',
                'items.plant:id,name,price,cost_price',
            ])
            ->whereIn('status', ['delivered', 'partially_delivered'])
            ->where(function ($q): void {
                $q->whereNotNull('personnel_id')
                    ->orWhereNotNull('secondary_personnel_id');
            })
            ->orderByDesc('id')
            ->get();

        $orderStatsByPerson = [];
        $totalAssignedOrders = 0;
        $totalCommissions = 0.0;

        $breakdownOrderEntries = [];
        $breakdownEvents = [];
        $breakdownStaffMap = [];
        $breakdownPrimaryTotal = 0.0;
        $breakdownSecondaryTotal = 0.0;
        $breakdownOrdersCount = 0;
        $breakdownNetSales = 0.0;
        $breakdownOrderProfit = 0.0;

        $ensureOrderStats = static function (int $pid) use (&$orderStatsByPerson): void {
            if (! isset($orderStatsByPerson[$pid])) {
                $orderStatsByPerson[$pid] = [
                    'orders_count' => 0,
                    'net_sales' => 0.0,
                    'eligible_profit' => 0.0,
                    'primary_commission_total' => 0.0,
                    'secondary_commission_total' => 0.0,
                    'commission_total' => 0.0,
                ];
            }
        };

        $ensureBreakdownStaff = static function (int $pid) use (&$breakdownStaffMap, $allStaffById, $allTimeBalances): void {
            if (! isset($breakdownStaffMap[$pid])) {
                $person = $allStaffById->get($pid);
                $bal = $allTimeBalances[$pid] ?? ['total_paid' => 0.0, 'unpaid_balance' => 0.0];
                $breakdownStaffMap[$pid] = [
                    'id' => $pid,
                    'full_name' => $person ? trim($person->first_name.' '.$person->last_name) : "Staff #{$pid}",
                    'role' => $person?->role ?? 'sales_handler',
                    'orders_count' => 0,
                    'trips_count' => 0,
                    'primary_commission' => 0.0,
                    'secondary_commission' => 0.0,
                    'driver_fee' => 0.0,
                    'total_earnings' => 0.0,
                    'lifetime_paid' => (float) ($bal['total_paid'] ?? 0.0),
                    'unpaid_balance' => (float) ($bal['unpaid_balance'] ?? 0.0),
                ];
            }
        };

        foreach ($deliveredOrders as $order) {
            $earnedDate = $this->resolveOrderEarnedDate($order);
            if (! $this->matchesDateBounds($earnedDate, $dateFrom, $dateTo, $hasDateFilter)) {
                continue;
            }

            $calc = $this->computeOrderBreakdown($order);
            $net = (float) $calc['net_total'];
            $orderProfit = (float) $calc['order_profit'];
            $pid = $order->personnel_id ? (int) $order->personnel_id : null;
            $spid = $order->secondary_personnel_id ? (int) $order->secondary_personnel_id : null;
            if ($spid !== null && $spid === $pid) {
                $spid = null;
            }

            $primaryComm = (float) ($order->commission_amount ?? 0);
            $secondaryComm = (float) ($order->secondary_commission_amount ?? 0);
            $primaryName = $order->personnel ? trim($order->personnel->first_name.' '.$order->personnel->last_name) : null;
            $secondaryName = $order->secondaryPersonnel ? trim($order->secondaryPersonnel->first_name.' '.$order->secondaryPersonnel->last_name) : null;

            $invoiceOrder = $this->buildInvoiceOrderPayload($order, $calc);

            $countedOrder = false;
            if ($pid !== null) {
                $ensureOrderStats($pid);
                $orderStatsByPerson[$pid]['orders_count']++;
                $orderStatsByPerson[$pid]['net_sales'] += $net;
                $orderStatsByPerson[$pid]['eligible_profit'] += $orderProfit;
                $orderStatsByPerson[$pid]['primary_commission_total'] += $primaryComm;
                $orderStatsByPerson[$pid]['commission_total'] += $primaryComm;
                $totalCommissions += $primaryComm;
                $countedOrder = true;

                if ($breakdownPersonnelId === null || $breakdownPersonnelId === $pid) {
                    $ensureBreakdownStaff($pid);
                    $breakdownStaffMap[$pid]['orders_count']++;
                    $breakdownStaffMap[$pid]['primary_commission'] += $primaryComm;
                    $breakdownPrimaryTotal += $primaryComm;
                    $breakdownOrdersCount++;
                    $breakdownNetSales += $net;
                    $breakdownOrderProfit += $orderProfit;

                    $breakdownEvents[] = [
                        'date' => $earnedDate,
                        'orders_count' => 1,
                        'trips_count' => 0,
                        'primary_commission' => $primaryComm,
                        'secondary_commission' => 0.0,
                        'driver_fee' => 0.0,
                    ];

                    $breakdownOrderEntries[] = [
                        'entry_key' => "ord-{$order->id}-p-{$pid}",
                        'order_id' => $order->id,
                        'personnel_id' => $pid,
                        'personnel_name' => $primaryName ?? "Staff #{$pid}",
                        'earned_date' => $earnedDate,
                        'ordered_at' => $order->ordered_at,
                        'delivered_at' => $order->delivered_at,
                        'status' => $order->status,
                        'is_realized' => true,
                        'is_pending' => false,
                        'price_type' => $order->price_type,
                        'customer_name' => $order->customer?->displayName() ?? 'Unknown Customer',
                        'assignment_role' => 'primary',
                        'co_staff_name' => $secondaryName,
                        'total_qty' => $calc['total_qty'],
                        'delivered_qty' => $calc['delivered_qty'],
                        'gross_sales' => $calc['gross_sales'],
                        'applied_discount' => $calc['applied_discount'],
                        'applied_shipping' => $calc['applied_shipping'],
                        'net_total' => $calc['net_total'],
                        'total_cost' => $calc['total_cost'],
                        'order_profit' => $calc['order_profit'],
                        'commission_rate' => (float) ($order->commission_rate ?? 0.0),
                        'commission_amount' => round($primaryComm, 2),
                        'projected_commission' => 0.0,
                        'math_items' => $calc['math_items'],
                        'invoice_order' => $invoiceOrder,
                    ];
                }
            }

            if ($spid !== null) {
                $ensureOrderStats($spid);
                $orderStatsByPerson[$spid]['orders_count']++;
                $orderStatsByPerson[$spid]['net_sales'] += $net;
                $orderStatsByPerson[$spid]['eligible_profit'] += $orderProfit;
                $orderStatsByPerson[$spid]['secondary_commission_total'] += $secondaryComm;
                $orderStatsByPerson[$spid]['commission_total'] += $secondaryComm;
                $totalCommissions += $secondaryComm;
                $countedOrder = true;

                if ($breakdownPersonnelId === null || $breakdownPersonnelId === $spid) {
                    $ensureBreakdownStaff($spid);
                    $breakdownStaffMap[$spid]['orders_count']++;
                    $breakdownStaffMap[$spid]['secondary_commission'] += $secondaryComm;
                    $breakdownSecondaryTotal += $secondaryComm;
                    if ($pid === null || $breakdownPersonnelId === $spid) {
                        $breakdownOrdersCount++;
                        $breakdownNetSales += $net;
                        $breakdownOrderProfit += $orderProfit;
                    }

                    $breakdownEvents[] = [
                        'date' => $earnedDate,
                        'orders_count' => $pid === null || $breakdownPersonnelId === $spid ? 1 : 0,
                        'trips_count' => 0,
                        'primary_commission' => 0.0,
                        'secondary_commission' => $secondaryComm,
                        'driver_fee' => 0.0,
                    ];

                    $breakdownOrderEntries[] = [
                        'entry_key' => "ord-{$order->id}-s-{$spid}",
                        'order_id' => $order->id,
                        'personnel_id' => $spid,
                        'personnel_name' => $secondaryName ?? "Staff #{$spid}",
                        'earned_date' => $earnedDate,
                        'ordered_at' => $order->ordered_at,
                        'delivered_at' => $order->delivered_at,
                        'status' => $order->status,
                        'is_realized' => true,
                        'is_pending' => false,
                        'price_type' => $order->price_type,
                        'customer_name' => $order->customer?->displayName() ?? 'Unknown Customer',
                        'assignment_role' => 'secondary',
                        'co_staff_name' => $primaryName,
                        'total_qty' => $calc['total_qty'],
                        'delivered_qty' => $calc['delivered_qty'],
                        'gross_sales' => $calc['gross_sales'],
                        'applied_discount' => $calc['applied_discount'],
                        'applied_shipping' => $calc['applied_shipping'],
                        'net_total' => $calc['net_total'],
                        'total_cost' => $calc['total_cost'],
                        'order_profit' => $calc['order_profit'],
                        'commission_rate' => (float) ($order->secondary_commission_rate ?? 0.0),
                        'commission_amount' => round($secondaryComm, 2),
                        'projected_commission' => 0.0,
                        'math_items' => $calc['math_items'],
                        'invoice_order' => $invoiceOrder,
                    ];
                }
            }

            if ($countedOrder) {
                $totalAssignedOrders++;
            }
        }

        usort($breakdownOrderEntries, function (array $a, array $b): int {
            $d = strcmp((string) $b['earned_date'], (string) $a['earned_date']);
            if ($d !== 0) {
                return $d;
            }
            $o = $b['order_id'] <=> $a['order_id'];

            return $o !== 0 ? $o : strcmp($a['assignment_role'], $b['assignment_role']);
        });

        $completedDeliveries = Delivery::query()
            ->where('status', 'completed')
            ->whereNotNull('personnel_id')
            ->with([
                'personnel:id,first_name,last_name',
                'orders:id,delivery_id',
                'deliveryOrderItems:id,delivery_id,order_id,quantity',
            ])
            ->when($dateFrom !== '', fn ($q) => $q->where('delivery_date', '>=', $dateFrom))
            ->when($dateTo !== '', fn ($q) => $q->where('delivery_date', '<=', $dateTo))
            ->orderByDesc('delivery_date')
            ->orderByDesc('id')
            ->get();

        $tripStatsByPerson = [];
        $totalCompletedTrips = 0;
        $totalDriverFees = 0.0;

        $breakdownTripEntries = [];
        $breakdownDriverTotal = 0.0;
        $breakdownTripsCount = 0;

        foreach ($completedDeliveries as $trip) {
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

            if ($breakdownPersonnelId === null || $breakdownPersonnelId === $pid) {
                $ensureBreakdownStaff($pid);
                $breakdownStaffMap[$pid]['trips_count']++;
                $breakdownStaffMap[$pid]['driver_fee'] += $fee;
                $breakdownDriverTotal += $fee;
                $breakdownTripsCount++;

                $ordersCount = $trip->deliveryOrderItems->isNotEmpty()
                    ? $trip->deliveryOrderItems->pluck('order_id')->unique()->count()
                    : $trip->orders->count();
                $plantsCount = $trip->deliveryOrderItems->isNotEmpty()
                    ? (int) $trip->deliveryOrderItems->sum('quantity')
                    : 0;

                $breakdownEvents[] = [
                    'date' => substr((string) $trip->delivery_date, 0, 10),
                    'orders_count' => 0,
                    'trips_count' => 1,
                    'primary_commission' => 0.0,
                    'secondary_commission' => 0.0,
                    'driver_fee' => $fee,
                ];

                $breakdownTripEntries[] = [
                    'id' => (int) $trip->id,
                    'personnel_id' => $pid,
                    'personnel_name' => $trip->personnel ? trim($trip->personnel->first_name.' '.$trip->personnel->last_name) : "Staff #{$pid}",
                    'delivery_date' => $trip->delivery_date,
                    'area' => $trip->area,
                    'status' => $trip->status,
                    'orders_count' => $ordersCount,
                    'plants_count' => $plantsCount,
                    'driver_fee' => round($fee, 2),
                    'notes' => $trip->notes,
                ];
            }
        }

        $periodPayouts = PersonnelPayout::query()
            ->with(['personnel:id,first_name,last_name,role', 'recordedBy:id,name,username'])
            ->when($dateFrom !== '', fn ($q) => $q->where('payout_date', '>=', $dateFrom))
            ->when($dateTo !== '', fn ($q) => $q->where('payout_date', '<=', $dateTo))
            ->orderByDesc('payout_date')
            ->orderByDesc('id')
            ->get();

        $periodPaidByPerson = [];
        $totalPeriodPaid = 0.0;
        $breakdownPayouts = [];
        $breakdownPeriodPaid = 0.0;

        foreach ($periodPayouts as $payout) {
            $pid = (int) $payout->personnel_id;
            $amt = (float) $payout->amount;
            $periodPaidByPerson[$pid] = ($periodPaidByPerson[$pid] ?? 0.0) + $amt;
            $totalPeriodPaid += $amt;

            if ($breakdownPersonnelId === null || $breakdownPersonnelId === $pid) {
                $breakdownPeriodPaid += $amt;
                $breakdownPayouts[] = $this->formatPayoutRow($payout);
            }
        }

        $filteredStaff = $allStaff->filter(function (Personnel $p) use ($search, $status, $role): bool {
            if ($status !== '' && in_array($status, self::STATUSES, true) && $p->status !== $status) {
                return false;
            }
            if ($role !== '' && in_array($role, Personnel::ROLES, true) && ($p->role ?? 'sales_handler') !== $role) {
                return false;
            }
            if ($search !== '') {
                $needle = mb_strtolower($search);
                $hay = mb_strtolower(implode(' ', array_filter([
                    $p->first_name,
                    $p->last_name,
                    $p->contact_no,
                    $p->email,
                ])));

                return str_contains($hay, $needle);
            }

            return true;
        });

        $rows = $filteredStaff
            ->map(function (Personnel $p) use ($orderStatsByPerson, $tripStatsByPerson, $allTimeBalances, $periodPaidByPerson): array {
                $os = $orderStatsByPerson[$p->id] ?? [
                    'orders_count' => 0,
                    'net_sales' => 0.0,
                    'eligible_profit' => 0.0,
                    'primary_commission_total' => 0.0,
                    'secondary_commission_total' => 0.0,
                    'commission_total' => 0.0,
                ];
                $ts = $tripStatsByPerson[$p->id] ?? ['trips_count' => 0, 'driver_fee_total' => 0.0];
                $bal = $allTimeBalances[$p->id] ?? [
                    'total_earnings' => 0.0,
                    'total_paid' => 0.0,
                    'unpaid_balance' => 0.0,
                ];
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
                    'primary_commission_total' => round($os['primary_commission_total'], 2),
                    'secondary_commission_total' => round($os['secondary_commission_total'], 2),
                    'commission_total' => $commTotal,
                    'driver_fee_total' => $driverTotal,
                    'total_earnings' => round($commTotal + $driverTotal, 2),
                    'lifetime_earnings' => round((float) $bal['total_earnings'], 2),
                    'lifetime_paid' => round((float) $bal['total_paid'], 2),
                    'period_paid' => round((float) ($periodPaidByPerson[$p->id] ?? 0.0), 2),
                    'unpaid_balance' => round((float) $bal['unpaid_balance'], 2),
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
                    'unpaid_balance' => $a['unpaid_balance'] <=> $b['unpaid_balance'],
                    default => $a['total_earnings'] <=> $b['total_earnings'],
                };

                if ($cmp !== 0) {
                    return $dir === 'asc' ? $cmp : -$cmp;
                }

                return strcmp($a['full_name'], $b['full_name']);
            })
            ->values();

        $totalLifetimePaid = 0.0;
        $totalUnpaidBalance = 0.0;
        foreach ($allTimeBalances as $bal) {
            $totalLifetimePaid += (float) $bal['total_paid'];
            $totalUnpaidBalance += (float) $bal['unpaid_balance'];
        }

        $allPersonnelOptions = $allStaff->map(function (Personnel $p) use ($allTimeBalances): array {
            $bal = $allTimeBalances[$p->id] ?? ['total_earnings' => 0.0, 'total_paid' => 0.0, 'unpaid_balance' => 0.0];

            return [
                'id' => $p->id,
                'full_name' => trim($p->first_name.' '.$p->last_name),
                'role' => $p->role ?? 'sales_handler',
                'status' => $p->status,
                'unpaid_balance' => round((float) $bal['unpaid_balance'], 2),
            ];
        })->values()->all();

        $breakdownStaffRows = array_values(array_map(function (array $row): array {
            $primary = round($row['primary_commission'], 2);
            $secondary = round($row['secondary_commission'], 2);
            $driver = round($row['driver_fee'], 2);

            return [
                ...$row,
                'primary_commission' => $primary,
                'secondary_commission' => $secondary,
                'driver_fee' => $driver,
                'total_earnings' => round($primary + $secondary + $driver, 2),
                'lifetime_paid' => round($row['lifetime_paid'], 2),
                'unpaid_balance' => round($row['unpaid_balance'], 2),
            ];
        }, $breakdownStaffMap));

        usort($breakdownStaffRows, function (array $a, array $b): int {
            $cmp = $b['total_earnings'] <=> $a['total_earnings'];

            return $cmp !== 0 ? $cmp : strcmp($a['full_name'], $b['full_name']);
        });

        if ($breakdownPersonnelId !== null) {
            $scopedBal = $allTimeBalances[$breakdownPersonnelId] ?? ['total_paid' => 0.0, 'unpaid_balance' => 0.0];
            $breakdownLifetimePaid = round((float) $scopedBal['total_paid'], 2);
            $breakdownUnpaid = round((float) $scopedBal['unpaid_balance'], 2);
        } else {
            $breakdownLifetimePaid = round($totalLifetimePaid, 2);
            $breakdownUnpaid = round($totalUnpaidBalance, 2);
        }

        $bPrimary = round($breakdownPrimaryTotal, 2);
        $bSecondary = round($breakdownSecondaryTotal, 2);
        $bDriver = round($breakdownDriverTotal, 2);

        return [
            'personnel' => $rows,
            'summary' => [
                'total_personnel' => $allStaff->count(),
                'active_personnel' => $allStaff->where('status', 'active')->count(),
                'total_assigned_orders' => $totalAssignedOrders,
                'total_completed_trips' => $totalCompletedTrips,
                'total_commissions' => round($totalCommissions, 2),
                'total_driver_fees' => round($totalDriverFees, 2),
                'total_earnings' => round($totalCommissions + $totalDriverFees, 2),
                'total_paid' => round($totalLifetimePaid, 2),
                'period_paid' => round($totalPeriodPaid, 2),
                'total_unpaid_balance' => round($totalUnpaidBalance, 2),
            ],
            'allPersonnelOptions' => $allPersonnelOptions,
            'incomeBreakdown' => [
                'selected_personnel_id' => $breakdownPersonnelId,
                'summary' => [
                    'orders_count' => $breakdownOrdersCount,
                    'trips_count' => $breakdownTripsCount,
                    'net_sales' => round($breakdownNetSales, 2),
                    'order_profit' => round($breakdownOrderProfit, 2),
                    'primary_commission' => $bPrimary,
                    'secondary_commission' => $bSecondary,
                    'driver_fee' => $bDriver,
                    'total_earnings' => round($bPrimary + $bSecondary + $bDriver, 2),
                    'period_paid' => round($breakdownPeriodPaid, 2),
                    'lifetime_paid' => $breakdownLifetimePaid,
                    'unpaid_balance' => $breakdownUnpaid,
                ],
                'trends' => $this->buildTrendsFromEvents($breakdownEvents),
                'staff_breakdown' => $breakdownStaffRows,
                'order_entries' => $breakdownOrderEntries,
                'trip_entries' => $breakdownTripEntries,
                'payouts' => $breakdownPayouts,
            ],
        ];
    }

    /**
     * Build complete earnings profile, trends, plant-by-plant math, trip history, and payouts for one staff member.
     *
     * @return array<string, mixed>
     */
    public function buildProfileData(Personnel $personnel, string $dateFrom, string $dateTo): array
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

        $allPayouts = PersonnelPayout::query()
            ->where('personnel_id', $pid)
            ->with(['personnel:id,first_name,last_name,role', 'recordedBy:id,name,username'])
            ->orderByDesc('payout_date')
            ->orderByDesc('id')
            ->get();

        $lifetimeOrdersCount = 0;
        $lifetimePrimaryComm = 0.0;
        $lifetimeSecondaryComm = 0.0;
        $lifetimeNetSales = 0.0;
        $lifetimeProfit = 0.0;

        $periodOrdersCount = 0;
        $periodPendingOrdersCount = 0;
        $periodPrimaryComm = 0.0;
        $periodSecondaryComm = 0.0;
        $periodProjectedCommission = 0.0;
        $periodNetSales = 0.0;
        $periodProfit = 0.0;

        $monthlyMap = [];
        $commissionHistory = [];
        $trendEvents = [];

        foreach ($allOrders as $order) {
            $isPrimary = (int) ($order->personnel_id ?? 0) === $pid;
            $assignmentRole = $isPrimary ? 'primary' : 'secondary';
            $isRealized = in_array($order->status, ['delivered', 'partially_delivered'], true);
            $isPending = in_array($order->status, ['waiting_delivery', 'will_order', 'will_pickup'], true);

            $calc = $this->computeOrderBreakdown($order);
            $net = (float) $calc['net_total'];
            $orderProfit = (float) $calc['order_profit'];
            $earnedDate = $isRealized ? $this->resolveOrderEarnedDate($order) : trim((string) ($order->ordered_at ?? ''));

            $rate = $isPrimary
                ? (float) ($order->commission_rate ?? 0.0)
                : (float) ($order->secondary_commission_rate ?? 0.0);
            $earnedComm = $isRealized
                ? ($isPrimary ? (float) ($order->commission_amount ?? 0.0) : (float) ($order->secondary_commission_amount ?? 0.0))
                : 0.0;
            $projectedComm = $isPending ? round($orderProfit * $rate, 2) : 0.0;

            if ($isRealized) {
                $lifetimeOrdersCount++;
                if ($isPrimary) {
                    $lifetimePrimaryComm += $earnedComm;
                } else {
                    $lifetimeSecondaryComm += $earnedComm;
                }
                $lifetimeNetSales += $net;
                $lifetimeProfit += $orderProfit;
            }

            if (! $this->matchesDateBounds($earnedDate, $dateFrom, $dateTo, $hasDateFilter)) {
                continue;
            }

            if ($isRealized) {
                $periodOrdersCount++;
                if ($isPrimary) {
                    $periodPrimaryComm += $earnedComm;
                } else {
                    $periodSecondaryComm += $earnedComm;
                }
                $periodNetSales += $net;
                $periodProfit += $orderProfit;

                $monthKey = preg_match('/^(\d{4}-\d{2})/', $earnedDate, $m) ? $m[1] : 'Undated';
                if (! isset($monthlyMap[$monthKey])) {
                    $monthlyMap[$monthKey] = [
                        'month' => $monthKey,
                        'orders_count' => 0,
                        'trips_count' => 0,
                        'net_sales' => 0.0,
                        'order_profit' => 0.0,
                        'primary_commission' => 0.0,
                        'secondary_commission' => 0.0,
                        'commission_total' => 0.0,
                        'driver_fee_total' => 0.0,
                    ];
                }
                $monthlyMap[$monthKey]['orders_count']++;
                $monthlyMap[$monthKey]['net_sales'] += $net;
                $monthlyMap[$monthKey]['order_profit'] += $orderProfit;
                if ($isPrimary) {
                    $monthlyMap[$monthKey]['primary_commission'] += $earnedComm;
                } else {
                    $monthlyMap[$monthKey]['secondary_commission'] += $earnedComm;
                }
                $monthlyMap[$monthKey]['commission_total'] += $earnedComm;

                $trendEvents[] = [
                    'date' => $earnedDate,
                    'orders_count' => 1,
                    'trips_count' => 0,
                    'primary_commission' => $isPrimary ? $earnedComm : 0.0,
                    'secondary_commission' => $isPrimary ? 0.0 : $earnedComm,
                    'driver_fee' => 0.0,
                ];
            } elseif ($isPending) {
                $periodPendingOrdersCount++;
                $periodProjectedCommission += $projectedComm;
            }

            $coStaffName = $isPrimary
                ? ($order->secondaryPersonnel ? trim($order->secondaryPersonnel->first_name.' '.$order->secondaryPersonnel->last_name) : null)
                : ($order->personnel ? trim($order->personnel->first_name.' '.$order->personnel->last_name) : null);

            $commissionHistory[] = [
                'order_id' => $order->id,
                'earned_date' => $isRealized ? $earnedDate : ($order->ordered_at ?: 'Undated'),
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
                'total_qty' => $calc['total_qty'],
                'delivered_qty' => $calc['delivered_qty'],
                'gross_sales' => $calc['gross_sales'],
                'applied_discount' => $calc['applied_discount'],
                'applied_shipping' => $calc['applied_shipping'],
                'net_total' => $calc['net_total'],
                'total_cost' => $calc['total_cost'],
                'order_profit' => $calc['order_profit'],
                'commission_rate' => $rate,
                'commission_amount' => round($earnedComm, 2),
                'projected_commission' => round($projectedComm, 2),
                'math_items' => $calc['math_items'],
                'invoice_order' => $this->buildInvoiceOrderPayload($order, $calc),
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

            if (! $this->matchesDateBounds((string) $trip->delivery_date, $dateFrom, $dateTo, $hasDateFilter)) {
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
                        'primary_commission' => 0.0,
                        'secondary_commission' => 0.0,
                        'commission_total' => 0.0,
                        'driver_fee_total' => 0.0,
                    ];
                }
                $monthlyMap[$monthKey]['trips_count']++;
                $monthlyMap[$monthKey]['driver_fee_total'] += $fee;

                $trendEvents[] = [
                    'date' => substr((string) $trip->delivery_date, 0, 10),
                    'orders_count' => 0,
                    'trips_count' => 1,
                    'primary_commission' => 0.0,
                    'secondary_commission' => 0.0,
                    'driver_fee' => $fee,
                ];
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

        $lifetimePaid = 0.0;
        $periodPaid = 0.0;
        $filteredPayouts = [];
        foreach ($allPayouts as $payout) {
            $amt = (float) $payout->amount;
            $lifetimePaid += $amt;
            if (! $this->matchesDateBounds((string) $payout->payout_date, $dateFrom, $dateTo, $hasDateFilter)) {
                continue;
            }
            $periodPaid += $amt;
            $filteredPayouts[] = $this->formatPayoutRow($payout);
        }

        $monthlyBreakdown = array_values(array_map(function (array $row): array {
            $primary = round($row['primary_commission'], 2);
            $secondary = round($row['secondary_commission'], 2);
            $comm = round($primary + $secondary, 2);
            $driver = round($row['driver_fee_total'], 2);

            return [
                'month' => $row['month'],
                'orders_count' => (int) $row['orders_count'],
                'trips_count' => (int) $row['trips_count'],
                'net_sales' => round($row['net_sales'], 2),
                'order_profit' => round($row['order_profit'], 2),
                'primary_commission' => $primary,
                'secondary_commission' => $secondary,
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

        $pPrimaryRounded = round($periodPrimaryComm, 2);
        $pSecondaryRounded = round($periodSecondaryComm, 2);
        $periodCommRounded = round($pPrimaryRounded + $pSecondaryRounded, 2);
        $periodDriverRounded = round($periodDriverFees, 2);

        $lPrimaryRounded = round($lifetimePrimaryComm, 2);
        $lSecondaryRounded = round($lifetimeSecondaryComm, 2);
        $lifetimeCommRounded = round($lPrimaryRounded + $lSecondaryRounded, 2);
        $lifetimeDriverRounded = round($lifetimeDriverFees, 2);
        $lifetimeEarnedRounded = round($lifetimeCommRounded + $lifetimeDriverRounded, 2);
        $lifetimePaidRounded = round($lifetimePaid, 2);
        $unpaidRounded = round(max(0.0, $lifetimeEarnedRounded - $lifetimePaidRounded), 2);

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
                'primary_commission_total' => $pPrimaryRounded,
                'secondary_commission_total' => $pSecondaryRounded,
                'commission_total' => $periodCommRounded,
                'projected_commission_total' => round($periodProjectedCommission, 2),
                'driver_fee_total' => $periodDriverRounded,
                'total_earnings' => round($periodCommRounded + $periodDriverRounded, 2),
                'period_paid' => round($periodPaid, 2),
                'unpaid_balance' => $unpaidRounded,
            ],
            'lifetime' => [
                'orders_count' => $lifetimeOrdersCount,
                'trips_count' => $lifetimeTripsCount,
                'net_sales' => round($lifetimeNetSales, 2),
                'eligible_profit' => round($lifetimeProfit, 2),
                'primary_commission_total' => $lPrimaryRounded,
                'secondary_commission_total' => $lSecondaryRounded,
                'commission_total' => $lifetimeCommRounded,
                'driver_fee_total' => $lifetimeDriverRounded,
                'total_earnings' => $lifetimeEarnedRounded,
                'total_paid' => $lifetimePaidRounded,
                'unpaid_balance' => $unpaidRounded,
            ],
            'incomeTrends' => $this->buildTrendsFromEvents($trendEvents),
            'monthlyBreakdown' => $monthlyBreakdown,
            'commissionHistory' => $commissionHistory,
            'tripHistory' => $tripHistory,
            'payouts' => $filteredPayouts,
            'allTimePayoutsCount' => $allPayouts->count(),
        ];
    }

    private function matchesDateBounds(string $rawDate, string $dateFrom, string $dateTo, bool $hasDateFilter): bool
    {
        if (! $hasDateFilter) {
            return true;
        }
        $raw = trim($rawDate);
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
    }

    /**
     * @param  array<string, mixed>  $calc
     * @return array<string, mixed>
     */
    private function buildInvoiceOrderPayload(Order $order, array $calc): array
    {
        $totalOrderComm = round((float) ($order->commission_amount ?? 0) + (float) ($order->secondary_commission_amount ?? 0), 2);

        return [
            'id' => $order->id,
            'customer_name' => $order->customer?->displayName() ?? 'Unknown Customer',
            'customer_address' => $order->customer?->address,
            'customer_contact' => $order->customer?->contact_no,
            'ordered_at' => $order->ordered_at,
            'status' => $order->status,
            'price_type' => $order->price_type,
            'order_discount' => round((float) ($order->order_discount ?? 0), 2),
            'shipping_fee' => round(max(0.0, (float) ($order->shipping_fee ?? 0)), 2),
            'personnel_name' => $order->personnel ? trim($order->personnel->first_name.' '.$order->personnel->last_name) : null,
            'secondary_personnel_name' => $order->secondaryPersonnel
                ? trim($order->secondaryPersonnel->first_name.' '.$order->secondaryPersonnel->last_name)
                : null,
            'commission_amount' => round((float) ($order->commission_amount ?? 0), 2),
            'secondary_commission_amount' => round((float) ($order->secondary_commission_amount ?? 0), 2),
            'total_commission_amount' => $totalOrderComm,
            'net_total' => $calc['full_net'],
            'total_cost' => $calc['full_cost'],
            'net_profit' => round((float) $calc['full_net'] - (float) $calc['full_cost'] - $totalOrderComm, 2),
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
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatPayoutRow(PersonnelPayout $payout): array
    {
        return [
            'id' => (int) $payout->id,
            'personnel_id' => (int) $payout->personnel_id,
            'personnel_name' => $payout->personnel ? trim($payout->personnel->first_name.' '.$payout->personnel->last_name) : "Staff #{$payout->personnel_id}",
            'personnel_role' => $payout->personnel?->role ?? 'sales_handler',
            'payout_date' => $payout->payout_date,
            'amount' => round((float) $payout->amount, 2),
            'notes' => $payout->notes,
            'recorded_by' => $payout->recordedBy?->name ?? $payout->recordedBy?->username ?? 'Admin',
            'created_at' => $payout->created_at?->toDateTimeString(),
        ];
    }
}

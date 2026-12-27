<?php

namespace App\Http\Controllers;

use App\Http\Requests\Order\SaveOrderRequest;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\Personnel;
use App\Models\Plant;
use App\Services\DeliveryService;
use App\Services\DuplicateCheckService;
use App\Services\ExpenseService;
use App\Services\OrderService;
use App\Services\SupplierService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class OrderController extends Controller
{
    public const STATUSES = ['will_order', 'waiting_delivery', 'will_pickup', 'partially_delivered', 'delivered', 'cancelled'];

    public const PRICE_TYPES = ['retail', 'pickup', 'discounted'];

    public function index(Request $request, DeliveryService $deliveryService, SupplierService $supplierService, ExpenseService $expenseService): Response
    {
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', '');
        $priceType = (string) $request->query('price_type', '');
        $personnelId = $request->query('personnel_id');

        $allowedSorts = ['id', 'ordered_at', 'customer', 'address', 'items_qty', 'price_type', 'status', 'net_total'];
        $rawSort = (string) $request->query('sort', 'id');
        $sort = in_array($rawSort, $allowedSorts, true) ? $rawSort : 'id';
        $dir = strtolower((string) $request->query('dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $query = Order::query()
            ->select('orders.*')
            ->with([
                'customer:id,first_name,last_name,fb_name,contact_no,address,landmark',
                'personnel:id,first_name,last_name',
                'secondaryPersonnel:id,first_name,last_name',
                'delivery:id,delivery_date,area,status,personnel_id,driver_fee,other_expenses,notes',
                'delivery.expenses:id,delivery_id,expense_category_id,amount,description',
                'items.plant:id,name,size,price,pickup_price,discounted_price,cost_price,stock_quantity',
                'items.lotAllocations.supplier:id,name',
            ])
            ->when($status !== '' && in_array($status, self::STATUSES, true), fn ($q) => $q->where('orders.status', $status))
            ->when($priceType !== '' && in_array($priceType, self::PRICE_TYPES, true), fn ($q) => $q->where('orders.price_type', $priceType))
            ->when($personnelId !== null && $personnelId !== '', function ($q) use ($personnelId): void {
                $pid = (int) $personnelId;
                $q->where(function ($sub) use ($pid): void {
                    $sub->where('orders.personnel_id', $pid)
                        ->orWhere('orders.secondary_personnel_id', $pid);
                });
            })
            ->when($search !== '', function ($q) use ($search): void {
                $like = '%'.$search.'%';
                $q->where(function ($sub) use ($like, $search): void {
                    if (ctype_digit($search)) {
                        $sub->orWhere('orders.id', (int) $search);
                    }
                    $sub->orWhereHas('customer', function ($cq) use ($like): void {
                        $cq->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like)
                            ->orWhere('fb_name', 'like', $like)
                            ->orWhere('contact_no', 'like', $like)
                            ->orWhere('address', 'like', $like)
                            ->orWhere('landmark', 'like', $like);
                    })->orWhereHas('items.plant', function ($pq) use ($like): void {
                        $pq->where('name', 'like', $like);
                    });
                });
            });

        match ($sort) {
            'customer' => $query
                ->leftJoin('customers', 'customers.id', '=', 'orders.customer_id')
                ->orderByRaw("CASE WHEN customers.fb_name IS NOT NULL AND TRIM(customers.fb_name) != '' AND UPPER(TRIM(customers.fb_name)) != 'N/A' THEN LOWER(TRIM(customers.fb_name)) ELSE LOWER(TRIM(COALESCE(customers.first_name, '') || ' ' || COALESCE(customers.last_name, ''))) END {$dir}")
                ->orderByDesc('orders.id'),
            'address' => $query
                ->leftJoin('customers', 'customers.id', '=', 'orders.customer_id')
                ->orderByRaw("CASE WHEN customers.address IS NULL OR TRIM(customers.address) = '' OR UPPER(TRIM(customers.address)) = 'N/A' THEN 1 ELSE 0 END ASC")
                ->orderByRaw("LOWER(TRIM(COALESCE(customers.address, ''))) {$dir}")
                ->orderByDesc('orders.id'),
            'items_qty' => $query
                ->withSum('items as items_qty', 'quantity')
                ->orderBy('items_qty', $dir)
                ->orderByDesc('orders.id'),
            'net_total' => $query
                ->leftJoinSub(
                    DB::table('order_items')
                        ->join('plants', 'plants.id', '=', 'order_items.plant_id')
                        ->selectRaw('order_items.order_id, COALESCE(SUM(order_items.quantity * COALESCE(order_items.unit_price, plants.price, 0)), 0) as gross_total')
                        ->groupBy('order_items.order_id'),
                    'og',
                    'og.order_id',
                    '=',
                    'orders.id'
                )
                ->orderByRaw("((CASE WHEN COALESCE(og.gross_total, 0) - COALESCE(orders.order_discount, 0) < 0 THEN 0 ELSE COALESCE(og.gross_total, 0) - COALESCE(orders.order_discount, 0) END) + COALESCE(orders.shipping_fee, 0)) {$dir}")
                ->orderByDesc('orders.id'),
            'ordered_at', 'price_type', 'status' => $query->orderBy("orders.{$sort}", $dir)->orderByDesc('orders.id'),
            default => $query->orderBy('orders.id', $dir),
        };

        $orders = $query->paginate(25)->withQueryString()->through(function (Order $order) use ($deliveryService): array {
            $gross = $order->items->sum(fn ($item) => (float) ($item->unit_price ?? $item->plant?->price ?? 0) * (int) $item->quantity);
            $cost = $order->items->sum(fn ($item) => (float) ($item->cost_price ?? $item->plant?->cost_price ?? 0) * (int) $item->quantity);
            $discount = (float) ($order->order_discount ?? 0);
            $shippingFee = max(0.0, (float) ($order->shipping_fee ?? 0));
            $commission = (float) ($order->commission_amount ?? 0);
            $secondaryCommission = (float) ($order->secondary_commission_amount ?? 0);
            $totalCommission = round($commission + $secondaryCommission, 2);
            $netTotal = max(0.0, $gross - $discount) + $shippingFee;

            $totalQty = (int) $order->items->sum('quantity');
            $deliveredQty = $order->status === 'delivered'
                ? $totalQty
                : ($order->status === 'partially_delivered' ? (int) $order->items->sum('delivered_quantity') : 0);
            $remainingQty = max(0, $totalQty - $deliveredQty);
            $deliveredGross = (float) $order->items->sum(function ($i) use ($order): float {
                $qty = $order->status === 'delivered' ? (int) $i->quantity : (int) $i->delivered_quantity;

                return (float) ($i->unit_price ?? $i->plant?->price ?? 0) * $qty;
            });
            $deliveredDiscount = $gross > 0 ? $discount * ($deliveredGross / $gross) : 0.0;
            $deliveredShipping = $gross > 0 ? $shippingFee * ($deliveredGross / $gross) : 0.0;
            $deliveredNetTotal = max(0.0, $deliveredGross - $deliveredDiscount) + $deliveredShipping;

            return [
                'id' => $order->id,
                'customer_id' => $order->customer_id,
                'customer_name' => $order->customer?->displayName() ?? 'Unknown Customer',
                'customer_real_name' => $order->customer?->secondaryName(),
                'customer_fb_name' => $order->customer?->fb_name,
                'customer_contact' => $order->customer?->contact_no,
                'customer_address' => $order->customer?->address,
                'customer_landmark' => $order->customer?->landmark,
                'personnel_id' => $order->personnel_id,
                'personnel_name' => $order->personnel ? trim($order->personnel->first_name.' '.$order->personnel->last_name) : null,
                'secondary_personnel_id' => $order->secondary_personnel_id,
                'secondary_personnel_name' => $order->secondaryPersonnel
                    ? trim($order->secondaryPersonnel->first_name.' '.$order->secondaryPersonnel->last_name)
                    : null,
                'delivery' => $order->delivery ? [
                    'id' => $order->delivery->id,
                    'delivery_date' => $order->delivery->delivery_date,
                    'area' => $order->delivery->area,
                    'status' => $order->delivery->status,
                    'personnel_id' => $order->delivery->personnel_id,
                    'driver_fee' => round((float) ($order->delivery->driver_fee ?? 0), 2),
                    'other_expenses' => round((float) ($order->delivery->other_expenses ?? 0), 2),
                    'notes' => $order->delivery->notes,
                    'expenses' => $order->delivery->expenses
                        ->map(fn ($e): array => [
                            'id' => $e->id,
                            'expense_category_id' => (int) $e->expense_category_id,
                            'amount' => round((float) $e->amount, 2),
                            'description' => $e->description,
                        ])
                        ->values()
                        ->all(),
                ] : null,
                'resolved_area' => $deliveryService->resolveLocation($order->customer?->address)['area'],
                'ordered_at' => $order->ordered_at,
                'delivered_at' => $order->delivered_at,
                'status' => $order->status,
                'price_type' => $order->price_type,
                'order_discount' => round($discount, 2),
                'shipping_fee' => round($shippingFee, 2),
                'commission_rate' => (float) $order->commission_rate,
                'commission_amount' => round($commission, 2),
                'secondary_commission_rate' => (float) ($order->secondary_commission_rate ?? 0),
                'secondary_commission_amount' => round($secondaryCommission, 2),
                'total_commission_amount' => $totalCommission,
                'gross_total' => round($gross, 2),
                'net_total' => round($netTotal, 2),
                'delivered_net_total' => round($deliveredNetTotal, 2),
                'total_qty' => $totalQty,
                'delivered_qty' => $deliveredQty,
                'remaining_qty' => $remainingQty,
                'total_cost' => round($cost, 2),
                'net_profit' => round($netTotal - $cost - $totalCommission, 2),
                'items' => $order->items->map(function ($item) use ($order): array {
                    $finalUnit = (float) ($item->unit_price ?? $item->plant?->price ?? 0);
                    $itemDisc = (float) ($item->item_discount ?? 0);
                    $qty = (int) $item->quantity;
                    $deliv = $order->status === 'delivered'
                        ? $qty
                        : ($order->status === 'partially_delivered' ? min($qty, (int) $item->delivered_quantity) : 0);

                    return [
                        'id' => $item->id,
                        'plant_id' => $item->plant_id,
                        'plant_name' => $item->plant?->name ?? 'Unknown Plant',
                        'plant_size' => $item->plant?->size,
                        'quantity' => $qty,
                        'delivered_quantity' => $deliv,
                        'remaining_quantity' => max(0, $qty - $deliv),
                        'unit_price' => $finalUnit,
                        'item_discount' => round($itemDisc, 2),
                        'is_freebie' => (bool) $item->is_freebie,
                        'base_unit_price' => round($finalUnit + $itemDisc, 2),
                        'cost_price' => (float) ($item->cost_price ?? $item->plant?->cost_price ?? 0),
                        'stock_quantity' => (int) ($item->plant?->stock_quantity ?? 0),
                        'line_total' => round($finalUnit * $qty, 2),
                        'lot_allocations' => $item->lotAllocations->map(fn ($alloc) => [
                            'id' => $alloc->id,
                            'supplier_name' => $alloc->supplier?->name ?? $alloc->source_label ?? 'Opening Stock',
                            'quantity' => (int) $alloc->quantity,
                            'unit_cost' => round((float) $alloc->unit_cost, 2),
                        ])->values()->all(),
                    ];
                })->values()->all(),
            ];
        });

        $customers = Customer::query()
            ->select(['id', 'fb_name', 'first_name', 'last_name', 'contact_no'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Customer $c) => [
                'id' => $c->id,
                'name' => $c->displayName(),
                'real_name' => $c->secondaryName(),
                'contact_no' => $c->contact_no,
            ]);

        $plants = Plant::query()
            ->with('classification:id,name')
            ->select(['id', 'classification_id', 'name', 'size', 'price', 'pickup_price', 'discounted_price', 'cost_price', 'stock_quantity'])
            ->orderBy('name')
            ->get()
            ->map(fn (Plant $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'size' => $p->size,
                'classification' => $p->classification?->name ?? 'Uncategorized',
                'price' => (float) $p->price,
                'pickup_price' => $p->pickup_price !== null ? (float) $p->pickup_price : null,
                'discounted_price' => $p->discounted_price !== null ? (float) $p->discounted_price : null,
                'cost_price' => $p->cost_price !== null ? (float) $p->cost_price : 0.0,
                'stock_quantity' => (int) $p->stock_quantity,
            ]);

        $personnelList = Personnel::query()
            ->select(['id', 'first_name', 'last_name', 'role', 'default_commission_rate', 'default_trip_fee', 'status'])
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get()
            ->map(fn (Personnel $p) => [
                'id' => $p->id,
                'name' => trim($p->first_name.' '.$p->last_name),
                'role' => $p->role ?? 'sales_handler',
                'default_commission_rate' => (float) ($p->default_commission_rate ?? 0.10),
                'default_trip_fee' => round((float) ($p->default_trip_fee ?? 0), 2),
                'status' => $p->status,
            ]);

        $rawNewOrderCustomerId = $request->query('new_order_customer_id');
        $initialOrderCustomerId = is_numeric($rawNewOrderCustomerId) && (int) $rawNewOrderCustomerId > 0
            ? (int) $rawNewOrderCustomerId
            : null;
        if ($initialOrderCustomerId !== null && ! $customers->contains('id', $initialOrderCustomerId)) {
            $initialOrderCustomerId = null;
        }

        return Inertia::render('Orders/Index', [
            'orders' => $orders,
            'filters' => [
                'search' => $search,
                'status' => $status,
                'price_type' => $priceType,
                'personnel_id' => $personnelId ? (int) $personnelId : null,
                'sort' => $sort,
                'dir' => $dir,
            ],
            'customers' => $customers,
            'initialOrderCustomerId' => $initialOrderCustomerId,
            'plants' => $plants,
            'personnel' => $personnelList,
            'deliveries' => $deliveryService->listDeliveries(),
            'deliveryCandidates' => $deliveryService->getPlannerOrders(),
            'deliveryAreas' => Delivery::AREAS,
            'suppliers' => $supplierService->getActiveSuppliersWithPrices(),
            'expenseCategories' => $expenseService->listCategories(),
            'activeTab' => $request->query('tab') === 'deliveries' ? 'deliveries' : 'orders',
        ]);
    }

    public function checkDuplicates(Request $request, DuplicateCheckService $duplicates): JsonResponse
    {
        $customerId = (int) $request->input('customer_id', 0);
        $items = is_array($request->input('items')) ? $request->input('items') : [];
        $priceType = (string) ($request->input('price_type') ?: 'retail');
        $orderDiscount = (float) ($request->input('order_discount') ?: 0);
        $shippingFee = max(0.0, (float) ($request->input('shipping_fee') ?: 0));
        $status = (string) ($request->input('status') ?: 'waiting_delivery');

        return response()->json([
            'matches' => $duplicates->findRecentDuplicateOrders($customerId, $items, $priceType, $orderDiscount, $status, 10, $shippingFee),
        ]);
    }

    public function store(SaveOrderRequest $request, OrderService $orderService, DuplicateCheckService $duplicates): RedirectResponse
    {
        $validated = $request->validated();
        $confirmDuplicate = (bool) ($validated['confirm_duplicate_order'] ?? false);
        unset($validated['confirm_duplicate_order']);

        if (! $confirmDuplicate) {
            $recentMatches = $duplicates->findRecentDuplicateOrders(
                (int) $validated['customer_id'],
                is_array($validated['items'] ?? null) ? $validated['items'] : [],
                (string) ($validated['price_type'] ?? 'retail'),
                (float) ($validated['order_discount'] ?? 0),
                (string) ($validated['status'] ?? 'waiting_delivery'),
                10,
                max(0.0, (float) ($validated['shipping_fee'] ?? 0)),
            );

            if ($recentMatches !== []) {
                $first = $recentMatches[0];

                return back()->withErrors([
                    'duplicate_order' => "Possible duplicate order: Order #{$first['id']} ({$first['items_summary']}) was just created {$first['created_at_human']} for this customer.",
                ]);
            }
        }

        $order = $orderService->createOrder($validated);

        return back()->with('success', "Order #{$order->id} created.");
    }

    public function update(SaveOrderRequest $request, Order $order, OrderService $orderService): RedirectResponse
    {
        $validated = $request->validated();
        unset($validated['confirm_duplicate_order']);

        $orderService->updateOrder($order, $validated);

        return back()->with('success', "Order #{$order->id} updated.");
    }

    public function updateStatus(
        Request $request,
        Order $order,
        OrderService $orderService,
        DeliveryService $deliveryService,
    ): RedirectResponse {
        $primaryStaffId = $request->input('primary_personnel_id');
        $isPickupCompletion = $request->input('status') === 'delivered'
            && empty($request->input('record_delivery'))
            && $request->exists('primary_personnel_id');
        $validated = $request->validate([
            'status' => ['required', Rule::in(self::STATUSES)],
            'record_delivery' => ['nullable', 'boolean'],
            'skip_stock_deduction' => ['nullable', 'boolean'],
            'delivery_date' => ['nullable', 'date'],
            'area' => ['nullable', 'string', 'max:120'],
            'personnel_id' => ['nullable', 'integer', 'exists:personnel,id'],
            'primary_personnel_id' => [$isPickupCompletion ? 'required' : 'nullable', 'integer', 'exists:personnel,id'],
            'primary_commission_rate' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'secondary_personnel_id' => [
                'nullable',
                'integer',
                'exists:personnel,id',
                function (string $attribute, mixed $value, \Closure $fail) use ($primaryStaffId): void {
                    if ($value !== null && $value !== '' && $primaryStaffId !== null && $primaryStaffId !== '' && (int) $value === (int) $primaryStaffId) {
                        $fail('Choose two different staff members for this pick-up order.');
                    }
                },
            ],
            'secondary_commission_rate' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'driver_fee' => ['nullable', 'numeric', 'min:0'],
            'other_expenses' => ['nullable', 'numeric', 'min:0'],
            'expenses' => ['nullable', 'array'],
            'expenses.*.expense_category_id' => ['required', 'integer', 'exists:expense_categories,id'],
            'expenses.*.amount' => ['required', 'numeric', 'min:0.01'],
            'expenses.*.description' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:500'],
            'sourcing' => ['nullable', 'array'],
            'sourcing.*.plant_id' => ['required', 'integer', 'exists:plants,id'],
            'sourcing.*.supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'sourcing.*.quantity' => ['required', 'integer', 'min:1'],
            'sourcing.*.unit_cost' => ['required', 'numeric', 'min:0'],
            'sourcing.*.notes' => ['nullable', 'string', 'max:255'],
        ], [
            'primary_personnel_id.required' => 'Please select a sales handler before marking this pick-up delivered.',
        ]);

        if ($validated['status'] === 'delivered' && ! empty($validated['record_delivery'])) {
            $trip = $deliveryService->completeSingleOrderDelivery($order, $validated);

            return back()->with('success', "Order #{$order->id} marked Delivered (Trip #{$trip->id} · {$trip->delivery_date}).");
        }

        $staffOverrides = [];
        if ($request->exists('primary_personnel_id')) {
            $staffOverrides['personnel_id'] = $validated['primary_personnel_id'] ?? null;
        }
        if ($request->exists('primary_commission_rate')) {
            $staffOverrides['commission_rate'] = $validated['primary_commission_rate'] ?? null;
        }
        if ($request->exists('secondary_personnel_id')) {
            $staffOverrides['secondary_personnel_id'] = $validated['secondary_personnel_id'] ?? null;
        }
        if ($request->exists('secondary_commission_rate')) {
            $staffOverrides['secondary_commission_rate'] = $validated['secondary_commission_rate'] ?? null;
        }

        $orderService->updateStatus(
            $order,
            $validated['status'],
            $validated['delivery_date'] ?? null,
            $staffOverrides,
            $validated['sourcing'] ?? [],
            (bool) ($validated['skip_stock_deduction'] ?? false),
        );

        return back()->with('success', "Order #{$order->id} status updated.");
    }

    public function updateFulfillment(Request $request, Order $order, OrderService $orderService): RedirectResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.order_item_id' => ['required', 'integer', 'exists:order_items,id'],
            'items.*.delivered_quantity' => ['required', 'integer', 'min:0'],
        ]);

        $map = [];
        foreach ($validated['items'] as $row) {
            $map[(int) $row['order_item_id']] = (int) $row['delivered_quantity'];
        }

        $updated = $orderService->recordPartialDelivery($order, $map);

        return back()->with('success', "Delivery quantities updated for Order #{$updated->id}.");
    }

    public function closePartial(Order $order, OrderService $orderService): RedirectResponse
    {
        $closed = $orderService->closePartialOrder($order);

        return back()->with('success', "Order #{$closed->id} leftover plants cancelled and order closed as Delivered.");
    }

    public function destroy(Order $order, OrderService $orderService): RedirectResponse
    {
        $id = $order->id;
        $orderService->deleteOrder($order);

        return back()->with('success', "Order #{$id} deleted and stock restored.");
    }
}

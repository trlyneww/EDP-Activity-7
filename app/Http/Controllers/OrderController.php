<?php

namespace App\Http\Controllers;

use App\Http\Requests\Order\SaveOrderRequest;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Personnel;
use App\Models\Plant;
use App\Services\OrderService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class OrderController extends Controller
{
    public const STATUSES = ['will_order', 'waiting_delivery', 'will_pickup', 'delivered'];

    public const PRICE_TYPES = ['retail', 'pickup', 'reseller'];

    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', '');
        $priceType = (string) $request->query('price_type', '');
        $personnelId = $request->query('personnel_id');

        $query = Order::query()
            ->with([
                'customer:id,first_name,last_name,contact_no,address',
                'personnel:id,first_name,last_name',
                'items.plant:id,name,price,pickup_price,reseller_price,cost_price',
            ])
            ->when($status !== '' && in_array($status, self::STATUSES, true), fn ($q) => $q->where('status', $status))
            ->when($priceType !== '' && in_array($priceType, self::PRICE_TYPES, true), fn ($q) => $q->where('price_type', $priceType))
            ->when($personnelId !== null && $personnelId !== '', fn ($q) => $q->where('personnel_id', (int) $personnelId))
            ->when($search !== '', function ($q) use ($search): void {
                $like = '%'.$search.'%';
                $q->where(function ($sub) use ($like, $search): void {
                    if (ctype_digit($search)) {
                        $sub->orWhere('id', (int) $search);
                    }
                    $sub->orWhereHas('customer', function ($cq) use ($like): void {
                        $cq->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like)
                            ->orWhere('contact_no', 'like', $like);
                    })->orWhereHas('items.plant', function ($pq) use ($like): void {
                        $pq->where('name', 'like', $like);
                    });
                });
            })
            ->orderByDesc('id');

        $orders = $query->paginate(25)->withQueryString()->through(function (Order $order): array {
            $gross = $order->items->sum(fn ($item) => (float) ($item->unit_price ?? $item->plant?->price ?? 0) * (int) $item->quantity);
            $cost = $order->items->sum(fn ($item) => (float) ($item->cost_price ?? $item->plant?->cost_price ?? 0) * (int) $item->quantity);
            $discount = (float) ($order->order_discount ?? 0);
            $commission = (float) ($order->commission_amount ?? 0);
            $netTotal = max(0.0, $gross - $discount);

            return [
                'id' => $order->id,
                'customer_id' => $order->customer_id,
                'customer_name' => trim(($order->customer?->first_name ?? '').' '.($order->customer?->last_name ?? '')) ?: 'Unknown Customer',
                'customer_contact' => $order->customer?->contact_no,
                'customer_address' => $order->customer?->address,
                'personnel_id' => $order->personnel_id,
                'personnel_name' => $order->personnel ? trim($order->personnel->first_name.' '.$order->personnel->last_name) : null,
                'ordered_at' => $order->ordered_at,
                'status' => $order->status,
                'price_type' => $order->price_type,
                'order_discount' => round($discount, 2),
                'commission_rate' => (float) $order->commission_rate,
                'commission_amount' => round($commission, 2),
                'gross_total' => round($gross, 2),
                'net_total' => round($netTotal, 2),
                'total_cost' => round($cost, 2),
                'net_profit' => round($netTotal - $cost - $commission, 2),
                'items' => $order->items->map(fn ($item) => [
                    'id' => $item->id,
                    'plant_id' => $item->plant_id,
                    'plant_name' => $item->plant?->name ?? 'Unknown Plant',
                    'quantity' => (int) $item->quantity,
                    'unit_price' => (float) ($item->unit_price ?? $item->plant?->price ?? 0),
                    'cost_price' => (float) ($item->cost_price ?? $item->plant?->cost_price ?? 0),
                    'line_total' => round((float) ($item->unit_price ?? $item->plant?->price ?? 0) * (int) $item->quantity, 2),
                ])->values()->all(),
            ];
        });

        $customers = Customer::query()
            ->select(['id', 'first_name', 'last_name', 'contact_no'])
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get()
            ->map(fn (Customer $c) => [
                'id' => $c->id,
                'name' => trim(($c->first_name ?? '').' '.($c->last_name ?? '')),
                'contact_no' => $c->contact_no,
            ]);

        $plants = Plant::query()
            ->with('classification:id,name')
            ->select(['id', 'classification_id', 'name', 'price', 'pickup_price', 'reseller_price', 'cost_price', 'stock_quantity'])
            ->orderBy('name')
            ->get()
            ->map(fn (Plant $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'classification' => $p->classification?->name ?? 'Uncategorized',
                'price' => (float) $p->price,
                'pickup_price' => $p->pickup_price !== null ? (float) $p->pickup_price : null,
                'reseller_price' => $p->reseller_price !== null ? (float) $p->reseller_price : null,
                'cost_price' => $p->cost_price !== null ? (float) $p->cost_price : 0.0,
                'stock_quantity' => (int) $p->stock_quantity,
            ]);

        $personnelList = Personnel::query()
            ->select(['id', 'first_name', 'last_name', 'status'])
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get()
            ->map(fn (Personnel $p) => [
                'id' => $p->id,
                'name' => trim($p->first_name.' '.$p->last_name),
                'status' => $p->status,
            ]);

        return Inertia::render('Orders/Index', [
            'orders' => $orders,
            'filters' => [
                'search' => $search,
                'status' => $status,
                'price_type' => $priceType,
                'personnel_id' => $personnelId ? (int) $personnelId : null,
            ],
            'customers' => $customers,
            'plants' => $plants,
            'personnel' => $personnelList,
        ]);
    }

    public function store(SaveOrderRequest $request, OrderService $orderService): RedirectResponse
    {
        $order = $orderService->createOrder($request->validated());

        return back()->with('success', "Order #{$order->id} created.");
    }

    public function update(SaveOrderRequest $request, Order $order, OrderService $orderService): RedirectResponse
    {
        $orderService->updateOrder($order, $request->validated());

        return back()->with('success', "Order #{$order->id} updated.");
    }

    public function updateStatus(Request $request, Order $order, OrderService $orderService): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(self::STATUSES)],
        ]);

        $orderService->updateStatus($order, $validated['status']);

        return back()->with('success', "Order #{$order->id} status updated.");
    }

    public function destroy(Order $order, OrderService $orderService): RedirectResponse
    {
        $id = $order->id;
        $orderService->deleteOrder($order);

        return back()->with('success', "Order #{$id} deleted and stock restored.");
    }
}

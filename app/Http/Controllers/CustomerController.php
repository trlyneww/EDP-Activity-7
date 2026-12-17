<?php

namespace App\Http\Controllers;

use App\Http\Requests\Customer\SaveCustomerRequest;
use App\Models\Customer;
use App\Models\ExportHistory;
use App\Services\DuplicateCheckService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class CustomerController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));

        $allowedSorts = ['id', 'name', 'contact_no', 'address', 'orders_count', 'total_spent'];
        $rawSort = (string) $request->query('sort', 'id');
        $sort = in_array($rawSort, $allowedSorts, true) ? $rawSort : 'id';
        $dir = strtolower((string) $request->query('dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $spendSubquery = DB::table('orders')
            ->leftJoin('order_items', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.status', 'delivered')
            ->selectRaw('orders.customer_id, COALESCE(SUM(order_items.quantity * COALESCE(order_items.unit_price, 0)), 0) as gross_spent');

        $discountSubquery = DB::table('orders')
            ->where('status', 'delivered')
            ->selectRaw('customer_id, COALESCE(SUM(COALESCE(order_discount, 0)), 0) as total_discount, COALESCE(SUM(COALESCE(shipping_fee, 0)), 0) as total_shipping')
            ->groupBy('customer_id');

        $spendSubquery->groupBy('orders.customer_id');

        $query = Customer::query()
            ->leftJoinSub($spendSubquery, 'cs', 'cs.customer_id', '=', 'customers.id')
            ->leftJoinSub($discountSubquery, 'cd', 'cd.customer_id', '=', 'customers.id')
            ->withCount('orders')
            ->select([
                'customers.*',
                DB::raw('COALESCE(cs.gross_spent, 0) - COALESCE(cd.total_discount, 0) + COALESCE(cd.total_shipping, 0) as total_spent'),
            ])
            ->when($search !== '', function ($q) use ($search): void {
                $like = '%'.$search.'%';
                $q->where(function ($sub) use ($like): void {
                    $sub->where('customers.first_name', 'like', $like)
                        ->orWhere('customers.last_name', 'like', $like)
                        ->orWhere('customers.fb_name', 'like', $like)
                        ->orWhere('customers.contact_no', 'like', $like)
                        ->orWhere('customers.address', 'like', $like)
                        ->orWhere('customers.landmark', 'like', $like);
                });
            });

        match ($sort) {
            'name' => $query->orderByRaw("CASE WHEN customers.fb_name IS NOT NULL AND TRIM(customers.fb_name) != '' AND UPPER(TRIM(customers.fb_name)) != 'N/A' THEN LOWER(TRIM(customers.fb_name)) ELSE LOWER(TRIM(COALESCE(customers.first_name, '') || ' ' || COALESCE(customers.last_name, ''))) END {$dir}")->orderByDesc('customers.id'),
            'orders_count' => $query->orderBy('orders_count', $dir)->orderByDesc('customers.id'),
            'total_spent' => $query->orderBy('total_spent', $dir)->orderByDesc('customers.id'),
            'contact_no', 'address' => $query->orderBy("customers.{$sort}", $dir)->orderByDesc('customers.id'),
            default => $query->orderBy('customers.id', $dir),
        };

        $customers = $query
            ->paginate(25)
            ->withQueryString()
            ->through(fn (Customer $c) => [
                'id' => $c->id,
                'first_name' => $c->first_name,
                'last_name' => $c->last_name,
                'fb_name' => $c->fb_name,
                'full_name' => $c->displayName(),
                'real_name' => $c->realName(),
                'secondary_name' => $c->secondaryName(),
                'contact_no' => $c->contact_no,
                'address' => $c->address,
                'landmark' => $c->landmark,
                'orders_count' => (int) $c->orders_count,
                'total_spent' => round(max(0.0, (float) $c->total_spent), 2),
                'created_at' => $c->created_at?->toDateString(),
            ]);

        return Inertia::render('Customers/Index', [
            'customers' => $customers,
            'totalCustomers' => Customer::count(),
            'filters' => [
                'search' => $search,
                'sort' => $sort,
                'dir' => $dir,
            ],
        ]);
    }

    public function show(Customer $customer): JsonResponse
    {
        $orders = $customer->orders()
            ->with(['items.plant:id,name', 'personnel:id,first_name,last_name'])
            ->orderByDesc('id')
            ->get()
            ->map(function ($order) {
                $gross = $order->items->sum(fn ($i) => (float) ($i->unit_price ?? 0) * (int) $i->quantity);
                $shipping = max(0.0, (float) ($order->shipping_fee ?? 0));

                return [
                    'id' => $order->id,
                    'ordered_at' => $order->ordered_at,
                    'status' => $order->status,
                    'price_type' => $order->price_type,
                    'shipping_fee' => round($shipping, 2),
                    'net_total' => round(max(0.0, $gross - (float) ($order->order_discount ?? 0)) + $shipping, 2),
                    'personnel_name' => $order->personnel ? trim($order->personnel->first_name.' '.$order->personnel->last_name) : null,
                    'items' => $order->items->map(fn ($i) => [
                        'plant_name' => $i->plant?->name ?? 'Plant',
                        'quantity' => (int) $i->quantity,
                        'unit_price' => (float) ($i->unit_price ?? 0),
                    ])->values()->all(),
                ];
            });

        return response()->json([
            'customer' => [
                'id' => $customer->id,
                'full_name' => $customer->displayName(),
                'real_name' => $customer->realName(),
                'secondary_name' => $customer->secondaryName(),
                'fb_name' => $customer->fb_name,
                'contact_no' => $customer->contact_no,
                'address' => $customer->address,
                'landmark' => $customer->landmark,
            ],
            'orders' => $orders,
        ]);
    }

    public function checkDuplicates(Request $request, DuplicateCheckService $duplicates): JsonResponse
    {
        $ignoreId = is_numeric($request->input('ignore_id')) ? (int) $request->input('ignore_id') : null;

        return response()->json([
            'matches' => $duplicates->findDuplicateCustomers($request->only([
                'first_name', 'last_name', 'fb_name', 'full_name', 'contact_no',
            ]), $ignoreId),
        ]);
    }

    public function store(SaveCustomerRequest $request, DuplicateCheckService $duplicates): RedirectResponse
    {
        $validated = $request->validated();
        $confirmDuplicate = (bool) ($validated['confirm_duplicate'] ?? false);
        unset($validated['confirm_duplicate']);

        $data = $this->normalizeOptionalFields($validated);

        if (! $confirmDuplicate) {
            $matches = $duplicates->findDuplicateCustomers($data);
            if ($matches !== []) {
                $first = $matches[0];
                $reasonText = implode(' & ', $first['reasons']);

                return back()->withErrors([
                    'duplicate_customer' => "Possible duplicate of existing customer '{$first['full_name']}' ({$reasonText}). Review the match or confirm Save Anyway.",
                ]);
            }
        }

        $data['lead_status'] = 'converted';
        $customer = Customer::create($data);

        return back()
            ->with('success', "Customer '{$customer->displayName()}' added.")
            ->with('created_customer', [
                'id' => $customer->id,
                'name' => $customer->displayName(),
            ]);
    }

    public function update(SaveCustomerRequest $request, Customer $customer, DuplicateCheckService $duplicates): RedirectResponse
    {
        $validated = $request->validated();
        $confirmDuplicate = (bool) ($validated['confirm_duplicate'] ?? false);
        unset($validated['confirm_duplicate']);

        $data = $this->normalizeOptionalFields($validated);

        if (! $confirmDuplicate) {
            $matches = $duplicates->findDuplicateCustomers($data, $customer->id);
            if ($matches !== []) {
                $first = $matches[0];
                $reasonText = implode(' & ', $first['reasons']);

                return back()->withErrors([
                    'duplicate_customer' => "Matches another existing customer '{$first['full_name']}' ({$reasonText}). Review the match or confirm Save Anyway.",
                ]);
            }
        }

        $customer->update($data);

        return back()->with('success', 'Customer record updated.');
    }

    public function destroy(Customer $customer): RedirectResponse
    {
        if ($customer->orders()->exists()) {
            return back()->with('error', 'Cannot delete customer with existing order history.');
        }

        $customer->delete();

        return back()->with('success', 'Customer deleted.');
    }

    public function exportCsv(): HttpResponse
    {
        $rows = Customer::query()->withCount('orders')->orderBy('id')->get();
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, ['ID', 'First Name', 'Last Name', 'FB Name', 'Contact No', 'Address', 'Landmark', 'Orders Count', 'Created At']);

        foreach ($rows as $c) {
            $orNa = static fn (?string $val): string => ($trimmed = trim((string) $val)) !== '' ? $trimmed : 'N/A';

            fputcsv($handle, [
                $c->id,
                $c->first_name,
                $c->last_name,
                $orNa($c->fb_name),
                $orNa($c->contact_no),
                $orNa($c->address),
                $orNa($c->landmark),
                $c->orders_count,
                $c->created_at?->toDateTimeString(),
            ]);
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        $fileName = 'customers_export_'.now()->format('Ymd_His').'.csv';
        if (Auth::id()) {
            ExportHistory::create([
                'file_name' => $fileName,
                'report_type' => 'Customer Report',
                'file_data' => $csv,
                'exported_by_user_id' => Auth::id(),
                'exported_at' => now()->toDateTimeString(),
            ]);
        }

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
        ]);
    }

    /**
     * Default blank optional customer fields to 'N/A' while keeping last_name clean for single-name entries.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeOptionalFields(array $data): array
    {
        $data['first_name'] = trim((string) ($data['first_name'] ?? ''));
        $data['last_name'] = trim((string) ($data['last_name'] ?? ''));

        foreach (['fb_name', 'contact_no', 'address', 'landmark'] as $field) {
            $trimmed = trim((string) ($data[$field] ?? ''));
            $data[$field] = $trimmed !== '' ? $trimmed : 'N/A';
        }

        return $data;
    }
}

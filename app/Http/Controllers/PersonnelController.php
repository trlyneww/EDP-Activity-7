<?php

namespace App\Http\Controllers;

use App\Http\Requests\Personnel\SavePersonnelRequest;
use App\Models\Personnel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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

        $allowedSorts = ['name', 'contact_no', 'status', 'orders_count', 'net_sales', 'commission_total'];
        $rawSort = (string) $request->query('sort', 'commission_total');
        $sort = in_array($rawSort, $allowedSorts, true) ? $rawSort : 'commission_total';
        $dir = strtolower((string) $request->query('dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $salesSub = DB::table('orders')
            ->leftJoin('order_items', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.status', 'delivered')
            ->whereNotNull('orders.personnel_id')
            ->selectRaw('orders.personnel_id, COALESCE(SUM(order_items.quantity * COALESCE(order_items.unit_price, 0)), 0) as gross_sales')
            ->groupBy('orders.personnel_id');

        $orderStatsSub = DB::table('orders')
            ->where('status', 'delivered')
            ->whereNotNull('personnel_id')
            ->selectRaw('personnel_id, COUNT(*) as order_count, COALESCE(SUM(COALESCE(commission_amount, 0)), 0) as commission_total, COALESCE(SUM(COALESCE(order_discount, 0)), 0) as discount_total')
            ->groupBy('personnel_id');

        $query = Personnel::query()
            ->leftJoinSub($orderStatsSub, 'os', 'os.personnel_id', '=', 'personnel.id')
            ->leftJoinSub($salesSub, 'ss', 'ss.personnel_id', '=', 'personnel.id')
            ->select([
                'personnel.*',
                DB::raw('COALESCE(os.order_count, 0) as orders_count'),
                DB::raw('COALESCE(os.commission_total, 0) as commission_total'),
                DB::raw('COALESCE(ss.gross_sales, 0) - COALESCE(os.discount_total, 0) as net_sales'),
            ])
            ->when($status !== '' && in_array($status, self::STATUSES, true), fn ($q) => $q->where('personnel.status', $status))
            ->when($search !== '', function ($q) use ($search): void {
                $like = '%'.$search.'%';
                $q->where(function ($sub) use ($like): void {
                    $sub->where('personnel.first_name', 'like', $like)
                        ->orWhere('personnel.last_name', 'like', $like)
                        ->orWhere('personnel.contact_no', 'like', $like)
                        ->orWhere('personnel.email', 'like', $like);
                });
            });

        match ($sort) {
            'name' => $query->orderBy('personnel.first_name', $dir)->orderBy('personnel.last_name', $dir),
            'orders_count', 'net_sales', 'commission_total' => $query->orderBy($sort, $dir)->orderBy('personnel.first_name'),
            'contact_no', 'status' => $query->orderBy("personnel.{$sort}", $dir)->orderBy('personnel.first_name'),
            default => $query->orderBy('commission_total', $dir)->orderBy('personnel.first_name'),
        };

        $personnel = $query
            ->get()
            ->map(fn (Personnel $p) => [
                'id' => $p->id,
                'first_name' => $p->first_name,
                'last_name' => $p->last_name,
                'full_name' => trim($p->first_name.' '.$p->last_name),
                'contact_no' => $p->contact_no,
                'email' => $p->email,
                'address' => $p->address,
                'status' => $p->status,
                'orders_count' => (int) $p->orders_count,
                'net_sales' => round(max(0.0, (float) $p->net_sales), 2),
                'commission_total' => round((float) $p->commission_total, 2),
            ]);

        $summary = [
            'total_personnel' => Personnel::count(),
            'active_personnel' => Personnel::where('status', 'active')->count(),
            'total_assigned_orders' => (int) DB::table('orders')->where('status', 'delivered')->whereNotNull('personnel_id')->count(),
            'total_commissions' => round((float) DB::table('orders')->where('status', 'delivered')->selectRaw('COALESCE(SUM(COALESCE(commission_amount, 0)), 0) as t')->value('t'), 2),
        ];

        return Inertia::render('Personnel/Index', [
            'personnel' => $personnel,
            'summary' => $summary,
            'filters' => [
                'search' => $search,
                'status' => $status,
                'sort' => $sort,
                'dir' => $dir,
            ],
        ]);
    }

    public function store(SavePersonnelRequest $request): RedirectResponse
    {
        $person = Personnel::create($request->validated());

        return back()->with('success', "Personnel '{$person->first_name} {$person->last_name}' added.");
    }

    public function update(SavePersonnelRequest $request, Personnel $personnel): RedirectResponse
    {
        $personnel->update($request->validated());

        return back()->with('success', 'Personnel record updated.');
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

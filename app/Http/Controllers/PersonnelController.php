<?php

namespace App\Http\Controllers;

use App\Http\Requests\Personnel\SavePersonnelRequest;
use App\Models\Personnel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class PersonnelController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', '');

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

        $personnel = Personnel::query()
            ->leftJoinSub($orderStatsSub, 'os', 'os.personnel_id', '=', 'personnel.id')
            ->leftJoinSub($salesSub, 'ss', 'ss.personnel_id', '=', 'personnel.id')
            ->select([
                'personnel.*',
                DB::raw('COALESCE(os.order_count, 0) as orders_count'),
                DB::raw('COALESCE(os.commission_total, 0) as commission_total'),
                DB::raw('COALESCE(ss.gross_sales, 0) - COALESCE(os.discount_total, 0) as net_sales'),
            ])
            ->when($status !== '' && in_array($status, ['active', 'inactive'], true), fn ($q) => $q->where('personnel.status', $status))
            ->when($search !== '', function ($q) use ($search): void {
                $like = '%'.$search.'%';
                $q->where(function ($sub) use ($like): void {
                    $sub->where('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('contact_no', 'like', $like)
                        ->orWhere('email', 'like', $like);
                });
            })
            ->orderByDesc('commission_total')
            ->orderBy('first_name')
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

    public function destroy(Personnel $personnel): RedirectResponse
    {
        $name = trim($personnel->first_name.' '.$personnel->last_name);
        $personnel->delete();

        return back()->with('success', "Personnel '{$name}' removed (historical orders preserved).");
    }
}

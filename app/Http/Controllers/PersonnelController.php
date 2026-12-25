<?php

namespace App\Http\Controllers;

use App\Http\Requests\Personnel\SavePersonnelRequest;
use App\Models\Personnel;
use App\Models\PersonnelPayout;
use App\Services\PersonnelIncomeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PersonnelController extends Controller
{
    public const STATUSES = ['active', 'inactive'];

    public function index(Request $request, PersonnelIncomeService $incomeService): Response
    {
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', '');
        $role = (string) $request->query('role', '');
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));
        $rawTab = (string) $request->query('tab', 'staff');
        $activeTab = in_array($rawTab, ['staff', 'breakdown'], true) ? $rawTab : 'staff';
        $rawBreakdownPid = $request->query('breakdown_personnel_id');
        $breakdownPersonnelId = is_numeric($rawBreakdownPid) && (int) $rawBreakdownPid > 0
            ? (int) $rawBreakdownPid
            : null;

        $allowedSorts = [
            'name', 'role', 'contact_no', 'status',
            'orders_count', 'trips_count', 'net_sales', 'commission_total', 'driver_fee_total', 'total_earnings', 'unpaid_balance',
        ];
        $rawSort = (string) $request->query('sort', 'total_earnings');
        $sort = in_array($rawSort, $allowedSorts, true) ? $rawSort : 'total_earnings';
        $dir = strtolower((string) $request->query('dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $data = $incomeService->buildIndexData([
            'search' => $search,
            'status' => $status,
            'role' => $role,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'sort' => $sort,
            'dir' => $dir,
            'breakdown_personnel_id' => $breakdownPersonnelId,
        ]);

        return Inertia::render('Personnel/Index', [
            ...$data,
            'roles' => Personnel::ROLES,
            'activeTab' => $activeTab,
            'filters' => [
                'search' => $search,
                'status' => $status,
                'role' => $role,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'sort' => $sort,
                'dir' => $dir,
                'breakdown_personnel_id' => $data['incomeBreakdown']['selected_personnel_id'],
            ],
        ]);
    }

    public function show(Request $request, Personnel $personnel, PersonnelIncomeService $incomeService): Response
    {
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));

        $profileData = $incomeService->buildProfileData($personnel, $dateFrom, $dateTo);

        return Inertia::render('Personnel/Show', [
            ...$profileData,
            'roles' => Personnel::ROLES,
            'filters' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
        ]);
    }

    public function exportCsv(Request $request, Personnel $personnel, PersonnelIncomeService $incomeService): HttpResponse
    {
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));

        $data = $incomeService->buildProfileData($personnel, $dateFrom, $dateTo);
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

    public function storePayout(Request $request, PersonnelIncomeService $incomeService): RedirectResponse
    {
        $validated = $request->validate([
            'personnel_id' => ['required', 'integer', 'exists:personnel,id'],
            'payout_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $payout = $incomeService->recordPayout($validated, Auth::id() ? (int) Auth::id() : null);
        $person = Personnel::find($payout->personnel_id);
        $name = $person ? trim($person->first_name.' '.$person->last_name) : 'staff member';
        $formatted = number_format((float) $payout->amount, 2);

        return back()->with('success', "Recorded payout of PHP {$formatted} for '{$name}'.");
    }

    public function updatePayout(Request $request, PersonnelPayout $payout, PersonnelIncomeService $incomeService): RedirectResponse
    {
        $validated = $request->validate([
            'personnel_id' => ['required', 'integer', 'exists:personnel,id'],
            'payout_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $incomeService->updatePayout($payout, $validated);

        return back()->with('success', 'Payout record updated.');
    }

    public function destroyPayout(PersonnelPayout $payout, PersonnelIncomeService $incomeService): RedirectResponse
    {
        $incomeService->deletePayout($payout);

        return back()->with('success', 'Payout record removed.');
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

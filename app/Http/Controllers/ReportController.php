<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\ExportHistory;
use App\Models\Order;
use App\Services\ReportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use PDO;

class ReportController extends Controller
{
    public const REPORT_TYPES = [
        'Sales Transactions Report',
        'Order Detail Report',
        'Customer Report',
    ];

    public const TREND_PERIODS = ['daily', 'weekly', 'monthly', 'yearly'];

    public function index(Request $request, ReportService $reports): Response
    {
        $data = $reports->getReportData(
            dateFrom: trim((string) $request->query('date_from', '')),
            dateTo: trim((string) $request->query('date_to', '')),
            rawStatus: (string) $request->query('status', 'delivered'),
            exportLimit: (int) $request->query('exports_limit', 5),
        );

        return Inertia::render('Reports/Index', [
            ...$data,
            'reportTypes' => self::REPORT_TYPES,
        ]);
    }

    public function generate(Request $request, ReportService $reports): RedirectResponse
    {
        $validated = $request->validate([
            'report_type' => ['required', Rule::in([...self::REPORT_TYPES, 'Sales Trend Report'])],
            'date_from' => ['nullable', 'string', 'max:30'],
            'date_to' => ['nullable', 'string', 'max:30'],
            'status' => ['nullable', 'string', 'max:40'],
            'trend_period' => ['nullable', Rule::in(self::TREND_PERIODS)],
        ]);

        $type = $validated['report_type'];
        $rawStatus = (string) ($validated['status'] ?? 'delivered');
        $status = in_array($rawStatus, OrderController::STATUSES, true) ? $rawStatus : 'delivered';
        $trendPeriod = in_array($validated['trend_period'] ?? 'daily', self::TREND_PERIODS, true)
            ? (string) ($validated['trend_period'] ?? 'daily')
            : 'daily';

        $csv = $type === 'Sales Trend Report'
            ? $this->buildTrendCsv($reports, $trendPeriod, $validated['date_from'] ?? '', $validated['date_to'] ?? '', $status)
            : $this->buildReportCsv($type, $validated['date_from'] ?? '', $validated['date_to'] ?? '', $status);

        $slug = $type === 'Sales Trend Report'
            ? "sales_trend_{$trendPeriod}"
            : strtolower(str_replace(' ', '_', $type));
        $fileName = "{$slug}_".now()->format('Ymd_His').'.csv';

        $pdo = DB::connection()->getPdo();
        $now = now()->toDateTimeString();
        $stmt = $pdo->prepare(
            'INSERT INTO export_history (file_name, report_type, file_data, exported_by_user_id, exported_at, created_at, updated_at)
             VALUES (:file_name, :report_type, :file_data, :user_id, :exported_at, :created_at, :updated_at)'
        );
        $stmt->bindValue(':file_name', $fileName, PDO::PARAM_STR);
        $stmt->bindValue(':report_type', $type, PDO::PARAM_STR);
        $stmt->bindValue(':file_data', $csv, PDO::PARAM_LOB);
        $stmt->bindValue(':user_id', (int) Auth::id(), PDO::PARAM_INT);
        $stmt->bindValue(':exported_at', $now, PDO::PARAM_STR);
        $stmt->bindValue(':created_at', $now, PDO::PARAM_STR);
        $stmt->bindValue(':updated_at', $now, PDO::PARAM_STR);
        $stmt->execute();

        return back()->with('success', "Generated '{$fileName}' and saved to Export History.");
    }

    public function downloadExport(ExportHistory $export): HttpResponse
    {
        $pdo = DB::connection()->getPdo();
        $stmt = $pdo->prepare('SELECT file_name, file_data FROM export_history WHERE id = ?');
        $stmt->execute([$export->id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        abort_unless($row !== false, 404);

        $fileName = (string) $row['file_name'];
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'csv' => 'text/csv; charset=UTF-8',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'png' => 'image/png',
            'pdf' => 'application/pdf',
            default => 'application/octet-stream',
        };

        return response((string) $row['file_data'], 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'attachment; filename="'.addslashes($fileName).'"',
        ]);
    }

    private function buildReportCsv(string $type, string $dateFrom, string $dateTo, string $status): string
    {
        $handle = fopen('php://temp', 'r+');

        if ($type === 'Customer Report') {
            fputcsv($handle, ['ID', 'First Name', 'Last Name', 'Contact No', 'Address', 'Lead Status', 'Orders Count']);
            foreach (Customer::query()->withCount('orders')->orderBy('id')->get() as $c) {
                fputcsv($handle, [$c->id, $c->first_name, $c->last_name, $c->contact_no, $c->address, $c->lead_status, $c->orders_count]);
            }
        } else {
            $ordersQuery = Order::query()
                ->with(['customer', 'personnel', 'items.plant'])
                ->when($status !== '' && in_array($status, OrderController::STATUSES, true), fn ($q) => $q->where('status', $status))
                ->when($dateFrom !== '' || $dateTo !== '', function ($q) use ($dateFrom, $dateTo): void {
                    $q->whereRaw("ordered_at GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]*'");
                    if ($dateFrom !== '') {
                        $q->where('ordered_at', '>=', $dateFrom);
                    }
                    if ($dateTo !== '') {
                        $q->where('ordered_at', '<=', $dateTo.' 23:59:59');
                    }
                })
                ->orderByDesc('id');

            if ($type === 'Order Detail Report') {
                fputcsv($handle, ['Order ID', 'Date', 'Customer', 'Status', 'Price Type', 'Plant', 'Qty', 'Unit Price', 'Line Total']);
                foreach ($ordersQuery->get() as $ord) {
                    $cust = trim(($ord->customer?->first_name ?? '').' '.($ord->customer?->last_name ?? ''));
                    foreach ($ord->items as $item) {
                        $unit = (float) ($item->unit_price ?? 0);
                        fputcsv($handle, [
                            $ord->id,
                            $ord->ordered_at,
                            $cust,
                            $ord->status,
                            $ord->price_type,
                            $item->plant?->name ?? 'Plant',
                            $item->quantity,
                            $unit,
                            $unit * (int) $item->quantity,
                        ]);
                    }
                }
            } else {
                fputcsv($handle, ['Order ID', 'Date', 'Customer', 'Personnel', 'Status', 'Price Type', 'Gross', 'Discount', 'Net', 'Commission']);
                foreach ($ordersQuery->get() as $ord) {
                    $cust = trim(($ord->customer?->first_name ?? '').' '.($ord->customer?->last_name ?? ''));
                    $staff = $ord->personnel ? trim($ord->personnel->first_name.' '.$ord->personnel->last_name) : '';
                    $gross = (float) $ord->items->sum(fn ($i) => (float) ($i->unit_price ?? 0) * (int) $i->quantity);
                    $disc = (float) ($ord->order_discount ?? 0);
                    fputcsv($handle, [
                        $ord->id,
                        $ord->ordered_at,
                        $cust,
                        $staff,
                        $ord->status,
                        $ord->price_type,
                        $gross,
                        $disc,
                        max(0.0, $gross - $disc),
                        (float) ($ord->commission_amount ?? 0),
                    ]);
                }
            }
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    private function buildTrendCsv(
        ReportService $reports,
        string $period,
        string $dateFrom,
        string $dateTo,
        string $status,
    ): string {
        $data = $reports->getReportData(
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            rawStatus: $status,
        );

        $rows = match ($period) {
            'weekly' => $data['weeklyTrend'],
            'monthly' => $data['monthlyTrend'],
            'yearly' => $data['yearlyTrend'],
            default => $data['dailyTrend'],
        };

        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, ['Period', 'Orders', 'Units Sold', 'Net Revenue (PHP)', 'Net Profit (PHP)', 'Margin (%)']);

        foreach ($rows as $row) {
            $label = match ($period) {
                'weekly' => "{$row['week']} ({$row['label']})",
                'monthly' => $row['month'],
                'yearly' => $row['year'],
                default => $row['date'],
            };
            fputcsv($handle, [
                $label,
                $row['order_count'],
                $row['units_sold'],
                $row['revenue'],
                $row['profit'],
                $row['margin_pct'],
            ]);
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }
}

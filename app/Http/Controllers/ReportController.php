<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\ExportHistory;
use App\Models\Order;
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

    public function index(Request $request): Response
    {
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));
        $rawStatus = (string) $request->query('status', 'delivered');
        $status = in_array($rawStatus, OrderController::STATUSES, true) ? $rawStatus : 'delivered';

        $applyOrderFilters = function ($query, string $prefix = '') use ($dateFrom, $dateTo, $status): void {
            $col = fn (string $c) => $prefix !== '' ? "{$prefix}.{$c}" : $c;
            $query->where($col('status'), $status);
            if ($dateFrom !== '' || $dateTo !== '') {
                $query->whereRaw($col('ordered_at')." GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]*'");
                if ($dateFrom !== '') {
                    $query->where($col('ordered_at'), '>=', $dateFrom);
                }
                if ($dateTo !== '') {
                    $query->where($col('ordered_at'), '<=', $dateTo.' 23:59:59');
                }
            }
        };

        $orderTotalsQuery = DB::table('orders');
        $applyOrderFilters($orderTotalsQuery);
        $orderTotals = $orderTotalsQuery
            ->selectRaw('COUNT(*) as order_count')
            ->selectRaw('COALESCE(SUM(COALESCE(order_discount, 0)), 0) as discounts')
            ->selectRaw('COALESCE(SUM(COALESCE(commission_amount, 0)), 0) as commissions')
            ->first();

        $itemTotalsQuery = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('plants', 'plants.id', '=', 'order_items.plant_id');
        $applyOrderFilters($itemTotalsQuery, 'orders');
        $itemTotals = $itemTotalsQuery
            ->selectRaw('COALESCE(SUM(order_items.quantity), 0) as units_sold')
            ->selectRaw('COALESCE(SUM(order_items.quantity * COALESCE(order_items.unit_price, plants.price, 0)), 0) as gross_revenue')
            ->selectRaw('COALESCE(SUM(order_items.quantity * COALESCE(order_items.cost_price, plants.cost_price, 0)), 0) as cost')
            ->first();

        $gross = (float) ($itemTotals->gross_revenue ?? 0);
        $discounts = (float) ($orderTotals->discounts ?? 0);
        $net = $gross - $discounts;
        $cost = (float) ($itemTotals->cost ?? 0);
        $commissions = (float) ($orderTotals->commissions ?? 0);

        $byClassQuery = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('plants', 'plants.id', '=', 'order_items.plant_id')
            ->leftJoin('classifications', 'classifications.id', '=', 'plants.classification_id');
        $applyOrderFilters($byClassQuery, 'orders');
        $byClassification = $byClassQuery
            ->selectRaw("COALESCE(classifications.name, 'Uncategorized') as classification")
            ->selectRaw('COALESCE(SUM(order_items.quantity), 0) as units_sold')
            ->selectRaw('COALESCE(SUM(order_items.quantity * COALESCE(order_items.unit_price, plants.price, 0)), 0) as revenue')
            ->groupBy('classifications.name')
            ->orderByDesc('revenue')
            ->get()
            ->map(fn ($r) => [
                'classification' => $r->classification,
                'units_sold' => (int) $r->units_sold,
                'revenue' => round((float) $r->revenue, 2),
            ])
            ->values()
            ->all();

        $tierOrdersQuery = DB::table('orders');
        $applyOrderFilters($tierOrdersQuery);
        $tierDiscounts = $tierOrdersQuery
            ->selectRaw('price_type, COUNT(*) as order_count, COALESCE(SUM(COALESCE(order_discount, 0)), 0) as discounts')
            ->groupBy('price_type')
            ->get()
            ->keyBy('price_type');

        $tierItemsQuery = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('plants', 'plants.id', '=', 'order_items.plant_id');
        $applyOrderFilters($tierItemsQuery, 'orders');
        $tierItems = $tierItemsQuery
            ->selectRaw('orders.price_type, COALESCE(SUM(order_items.quantity * COALESCE(order_items.unit_price, plants.price, 0)), 0) as gross')
            ->groupBy('orders.price_type')
            ->pluck('gross', 'price_type');

        $byPriceTier = [];
        foreach (OrderController::PRICE_TYPES as $tier) {
            $ord = $tierDiscounts->get($tier);
            $tierGross = (float) ($tierItems[$tier] ?? 0);
            $tierDisc = (float) ($ord->discounts ?? 0);
            $byPriceTier[] = [
                'price_type' => $tier,
                'order_count' => (int) ($ord->order_count ?? 0),
                'revenue' => round($tierGross - $tierDisc, 2),
            ];
        }

        $exports = ExportHistory::query()
            ->with('exporter:id,username,name')
            ->select(['id', 'file_name', 'report_type', 'exported_by_user_id', 'exported_at'])
            ->selectRaw('LENGTH(file_data) as file_bytes')
            ->orderByDesc('id')
            ->get()
            ->map(fn (ExportHistory $e) => [
                'id' => $e->id,
                'file_name' => $e->file_name,
                'report_type' => $e->report_type,
                'exported_by' => $e->exporter?->name ?? $e->exporter?->username ?? 'Admin',
                'exported_at' => $e->exported_at?->toDateTimeString() ?? (string) $e->getRawOriginal('exported_at'),
                'file_bytes' => (int) ($e->file_bytes ?? 0),
            ]);

        return Inertia::render('Reports/Index', [
            'summary' => [
                'order_count' => (int) ($orderTotals->order_count ?? 0),
                'units_sold' => (int) ($itemTotals->units_sold ?? 0),
                'gross_revenue' => round($gross, 2),
                'discounts' => round($discounts, 2),
                'net_revenue' => round($net, 2),
                'cost' => round($cost, 2),
                'commissions' => round($commissions, 2),
                'net_profit' => round($net - $cost - $commissions, 2),
            ],
            'byClassification' => $byClassification,
            'byPriceTier' => $byPriceTier,
            'exportHistory' => $exports,
            'reportTypes' => self::REPORT_TYPES,
            'filters' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'status' => $status,
            ],
        ]);
    }

    public function generate(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'report_type' => ['required', Rule::in(self::REPORT_TYPES)],
            'date_from' => ['nullable', 'string', 'max:30'],
            'date_to' => ['nullable', 'string', 'max:30'],
            'status' => ['nullable', 'string', 'max:40'],
        ]);

        $type = $validated['report_type'];
        $rawStatus = (string) ($validated['status'] ?? 'delivered');
        $status = in_array($rawStatus, OrderController::STATUSES, true) ? $rawStatus : 'delivered';
        $csv = $this->buildReportCsv($type, $validated['date_from'] ?? '', $validated['date_to'] ?? '', $status);
        $slug = strtolower(str_replace(' ', '_', $type));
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
}

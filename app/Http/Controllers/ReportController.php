<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Delivery;
use App\Models\ExportHistory;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PlantLoss;
use App\Models\Restock;
use App\Services\DeliveryService;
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
        $rawTab = (string) $request->query('tab', 'sales');
        $activeTab = in_array($rawTab, ['sales', 'restocks', 'deliveries', 'losses'], true) ? $rawTab : 'sales';

        $data = $reports->getReportData(
            dateFrom: trim((string) $request->query('date_from', '')),
            dateTo: trim((string) $request->query('date_to', '')),
            rawStatus: (string) $request->query('status', 'delivered'),
            exportLimit: (int) $request->query('exports_limit', 5),
            rawRestockMode: (string) $request->query('restock_mode', 'all'),
        );

        return Inertia::render('Reports/Index', [
            ...$data,
            'reportTypes' => self::REPORT_TYPES,
            'activeTab' => $activeTab,
        ]);
    }

    public function generate(Request $request, ReportService $reports): RedirectResponse
    {
        $validated = $request->validate([
            'report_type' => ['required', Rule::in([...self::REPORT_TYPES, 'Sales Trend Report', 'Restock Report', 'Delivery Trips Report', 'Delivery Revenue Sheet', 'Plant Losses Report'])],
            'date_from' => ['nullable', 'string', 'max:30'],
            'date_to' => ['nullable', 'string', 'max:30'],
            'status' => ['nullable', 'string', 'max:40'],
            'trend_period' => ['nullable', Rule::in(self::TREND_PERIODS)],
            'restock_mode' => ['nullable', Rule::in(ReportService::RESTOCK_MODES)],
        ]);

        $type = $validated['report_type'];
        $rawStatus = (string) ($validated['status'] ?? 'delivered');
        $status = in_array($rawStatus, OrderController::STATUSES, true) ? $rawStatus : 'delivered';
        $trendPeriod = in_array($validated['trend_period'] ?? 'daily', self::TREND_PERIODS, true)
            ? (string) ($validated['trend_period'] ?? 'daily')
            : 'daily';
        $restockMode = in_array($validated['restock_mode'] ?? 'all', ReportService::RESTOCK_MODES, true)
            ? (string) ($validated['restock_mode'] ?? 'all')
            : 'all';

        $csv = match ($type) {
            'Sales Trend Report' => $this->buildTrendCsv($reports, $trendPeriod, $validated['date_from'] ?? '', $validated['date_to'] ?? '', $status),
            'Restock Report' => $this->buildRestockCsv($validated['date_from'] ?? '', $validated['date_to'] ?? '', $restockMode),
            'Delivery Trips Report' => $this->buildDeliveryTripsCsv($validated['date_from'] ?? '', $validated['date_to'] ?? ''),
            'Delivery Revenue Sheet' => $this->buildDeliveryRevenueSheetCsv(app(DeliveryService::class), $validated['date_from'] ?? '', $validated['date_to'] ?? ''),
            'Plant Losses Report' => $this->buildPlantLossesCsv($validated['date_from'] ?? '', $validated['date_to'] ?? ''),
            default => $this->buildReportCsv($type, $validated['date_from'] ?? '', $validated['date_to'] ?? '', $status),
        };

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
            fputcsv($handle, ['ID', 'FB Name', 'First Name', 'Last Name', 'Contact No', 'Address', 'Orders Count']);
            foreach (Customer::query()->withCount('orders')->orderBy('id')->get() as $c) {
                fputcsv($handle, [$c->id, $c->fb_name, $c->first_name, $c->last_name, $c->contact_no, $c->address, $c->orders_count]);
            }
        } else {
            $ordersQuery = Order::query()
                ->with(['customer', 'personnel', 'secondaryPersonnel', 'items.plant'])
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
                    $cust = $ord->customer?->displayName() ?? '';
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
                fputcsv($handle, ['Order ID', 'Date', 'Customer', 'Personnel', 'Status', 'Price Type', 'Gross', 'Discount', 'Shipping Fee', 'Net', 'Commission']);
                foreach ($ordersQuery->get() as $ord) {
                    $cust = $ord->customer?->displayName() ?? '';
                    $staffList = array_values(array_filter([
                        $ord->personnel ? trim($ord->personnel->first_name.' '.$ord->personnel->last_name) : '',
                        $ord->secondaryPersonnel ? trim($ord->secondaryPersonnel->first_name.' '.$ord->secondaryPersonnel->last_name) : '',
                    ], fn (string $n) => $n !== ''));
                    $staff = implode(' & ', $staffList);
                    $gross = (float) $ord->items->sum(fn ($i) => (float) ($i->unit_price ?? 0) * (int) $i->quantity);
                    $disc = (float) ($ord->order_discount ?? 0);
                    $ship = max(0.0, (float) ($ord->shipping_fee ?? 0));
                    $totalComm = round((float) ($ord->commission_amount ?? 0) + (float) ($ord->secondary_commission_amount ?? 0), 2);
                    fputcsv($handle, [
                        $ord->id,
                        $ord->ordered_at,
                        $cust,
                        $staff,
                        $ord->status,
                        $ord->price_type,
                        $gross,
                        $disc,
                        $ship,
                        max(0.0, $gross - $disc) + $ship,
                        $totalComm,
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

    private function buildRestockCsv(string $dateFrom, string $dateTo, string $restockMode): string
    {
        $restocks = Restock::query()
            ->with(['supplier:id,name', 'items.plant.classification'])
            ->when($dateFrom !== '', fn ($q) => $q->where('restocked_at', '>=', $dateFrom))
            ->when($dateTo !== '', fn ($q) => $q->where('restocked_at', '<=', $dateTo))
            ->when($restockMode === 'stock_applied', fn ($q) => $q->where('stock_applied', true))
            ->when($restockMode === 'history_only', fn ($q) => $q->where('stock_applied', false))
            ->orderByDesc('restocked_at')
            ->orderByDesc('id')
            ->get();

        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, ['Restock ID', 'Date', 'Mode', 'Supplier / Source', 'Plant', 'Classification', 'Qty', 'Unit Cost (PHP)', 'Line Total (PHP)', 'Notes']);

        foreach ($restocks as $restock) {
            $modeLabel = $restock->stock_applied ? 'Stock Added' : 'History Only';
            $supplierLabel = $restock->supplier?->name ?? $restock->source ?? 'Walk-in / Custom';

            foreach ($restock->items as $item) {
                fputcsv($handle, [
                    $restock->id,
                    $restock->restocked_at,
                    $modeLabel,
                    $supplierLabel,
                    $item->plant?->name ?? "Plant #{$item->plant_id}",
                    $item->plant?->classification?->name ?? 'Uncategorized',
                    (int) $item->quantity,
                    round((float) ($item->unit_cost ?? 0), 2),
                    round((float) $item->line_total, 2),
                    $restock->notes ?? '',
                ]);
            }
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    private function buildDeliveryTripsCsv(string $dateFrom, string $dateTo): string
    {
        $deliveries = Delivery::query()
            ->where('status', '!=', 'cancelled')
            ->with(['personnel:id,first_name,last_name', 'sourcingItems', 'orders.items.plant:id,price,cost_price'])
            ->when($dateFrom !== '', fn ($q) => $q->where('delivery_date', '>=', $dateFrom))
            ->when($dateTo !== '', fn ($q) => $q->where('delivery_date', '<=', $dateTo))
            ->orderByDesc('delivery_date')
            ->orderByDesc('id')
            ->get();

        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, [
            'Trip ID', 'Delivery Date', 'Area', 'Status', 'Driver',
            'Orders', 'Total Plants', 'Own Stock Plants', 'Supplier Sourced Plants',
            'Net Revenue (PHP)', 'Driver Fee (PHP)', 'Other Expenses (PHP)', 'Net Profit (PHP)', 'Sourcing Spend (PHP)', 'Notes',
        ]);

        foreach ($deliveries as $delivery) {
            $tripPlants = 0;
            $tripRev = 0.0;
            $tripCost = 0.0;

            foreach ($delivery->orders as $order) {
                $gross = (float) $order->items->sum(
                    fn (OrderItem $i) => (float) ($i->unit_price ?? $i->plant?->price ?? 0) * (int) $i->quantity
                );
                $cost = (float) $order->items->sum(
                    fn (OrderItem $i) => (float) ($i->cost_price ?? $i->plant?->cost_price ?? 0) * (int) $i->quantity
                );
                $tripRev += max(0.0, $gross - (float) ($order->order_discount ?? 0)) + max(0.0, (float) ($order->shipping_fee ?? 0));
                $tripCost += $cost;
                $tripPlants += (int) $order->items->sum('quantity');
            }

            $sourcedPlants = min($tripPlants, (int) $delivery->sourcingItems->sum('quantity'));
            $ownPlants = max(0, $tripPlants - $sourcedPlants);
            $sourcingSpend = (float) $delivery->sourcingItems->sum('line_total');
            $driverFee = round((float) ($delivery->driver_fee ?? 0), 2);
            $otherExpenses = round((float) ($delivery->other_expenses ?? 0), 2);

            fputcsv($handle, [
                $delivery->id,
                $delivery->delivery_date,
                $delivery->area,
                ucfirst((string) $delivery->status),
                $delivery->personnel ? trim($delivery->personnel->first_name.' '.$delivery->personnel->last_name) : '',
                $delivery->orders->count(),
                $tripPlants,
                $ownPlants,
                $sourcedPlants,
                round($tripRev, 2),
                $driverFee,
                $otherExpenses,
                round($tripRev - $tripCost - $driverFee - $otherExpenses, 2),
                round($sourcingSpend, 2),
                $delivery->notes ?? '',
            ]);
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    private function buildDeliveryRevenueSheetCsv(DeliveryService $deliveryService, string $dateFrom, string $dateTo): string
    {
        $deliveries = Delivery::query()
            ->where('status', '!=', 'cancelled')
            ->with([
                'sourcingItems.supplier:id,name',
                'orders.items.plant:id,name,price,cost_price',
                'deliveryOrderItems.order.items.plant:id,name,price,cost_price',
                'deliveryOrderItems.plant:id,name,price,cost_price',
            ])
            ->when($dateFrom !== '', fn ($q) => $q->where('delivery_date', '>=', $dateFrom))
            ->when($dateTo !== '', fn ($q) => $q->where('delivery_date', '<=', $dateTo))
            ->orderByDesc('delivery_date')
            ->orderByDesc('id')
            ->get();

        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, [
            'Trip ID', 'Delivery Date', 'Area', 'Status',
            'Plant', 'Source', 'Qty', 'Avg Unit Price (PHP)',
            'Revenue (PHP)', 'Unit Cost (PHP)', 'Total Cost (PHP)', 'Sub-Profit (PHP)', 'Margin (%)',
        ]);

        foreach ($deliveries as $delivery) {
            $sheet = $deliveryService->buildTripRevenueSheet($delivery);
            foreach ($sheet['rows'] as $row) {
                fputcsv($handle, [
                    $delivery->id,
                    $delivery->delivery_date,
                    $delivery->area,
                    ucfirst((string) $delivery->status),
                    $row['plant_name'],
                    $row['source_name'],
                    $row['qty'],
                    $row['avg_unit_price'],
                    $row['revenue'],
                    $row['unit_cost'],
                    $row['total_cost'],
                    $row['sub_profit'],
                    $row['margin_pct'],
                ]);
            }
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    private function buildPlantLossesCsv(string $dateFrom, string $dateTo): string
    {
        $losses = PlantLoss::query()
            ->with(['user:id,name', 'delivery:id,delivery_date,area', 'items.plant.classification'])
            ->when($dateFrom !== '', fn ($q) => $q->where('lost_at', '>=', $dateFrom))
            ->when($dateTo !== '', fn ($q) => $q->where('lost_at', '<=', $dateTo))
            ->orderByDesc('lost_at')
            ->orderByDesc('id')
            ->get();

        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, [
            'Loss ID', 'Date', 'Location', 'Delivery Trip', 'Mode',
            'Plant', 'Size', 'Classification', 'Qty Lost',
            'Unit Cost (PHP)', 'Total Loss (PHP)', 'Recorded By', 'Notes',
        ]);

        foreach ($losses as $loss) {
            $modeLabel = $loss->stock_applied ? 'Stock Subtracted' : 'History Only';
            $tripLabel = $loss->delivery ? "Trip #{$loss->delivery->id} ({$loss->delivery->area})" : '';
            $locLabel = ucfirst((string) $loss->location);

            foreach ($loss->items as $item) {
                fputcsv($handle, [
                    $loss->id,
                    $loss->lost_at,
                    $locLabel,
                    $tripLabel,
                    $modeLabel,
                    $item->plant?->name ?? "Plant #{$item->plant_id}",
                    $item->plant?->size ?? '',
                    $item->plant?->classification?->name ?? 'Uncategorized',
                    (int) $item->quantity,
                    round((float) $item->unit_cost, 2),
                    round((float) $item->line_total, 2),
                    $loss->user?->name ?? '',
                    $loss->notes ?? '',
                ]);
            }
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }
}

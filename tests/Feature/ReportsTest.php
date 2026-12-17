<?php

namespace Tests\Feature;

use App\Models\Classification;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\DeliverySourcingItem;
use App\Models\ExportHistory;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Plant;
use App\Models\Restock;
use App\Models\RestockItem;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ReportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_reports_analytics_and_limited_export_history(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);

        $class = Classification::create(['name' => 'Grafted']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Mango',
            'price' => 300,
            'cost_price' => 150,
            'stock_quantity' => 10,
        ]);
        $customer = Customer::create([
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'lead_status' => 'converted',
        ]);

        $order = Order::create([
            'customer_id' => $customer->id,
            'ordered_at' => '2026-11-10',
            'status' => 'delivered',
            'price_type' => 'retail',
            'order_discount' => 0,
            'commission_amount' => 30,
        ]);
        OrderItem::create([
            'order_id' => $order->id,
            'plant_id' => $plant->id,
            'quantity' => 2,
            'unit_price' => 300,
            'cost_price' => 150,
        ]);

        // Seed 7 export rows to confirm default report view limits history to 5
        for ($i = 1; $i <= 7; $i++) {
            ExportHistory::create([
                'file_name' => "export_{$i}.csv",
                'report_type' => 'Sales Transactions Report',
                'file_data' => "row,{$i}\n",
                'exported_by_user_id' => $user->id,
                'exported_at' => now()->toDateTimeString(),
            ]);
        }

        $this->actingAs($user)
            ->get('/reports')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Index')
                ->where('summary.order_count', 1)
                ->where('summary.net_revenue', 600)
                ->where('summary.net_profit', 270)
                ->where('summary.avg_order_value', 600)
                ->where('summary.profit_margin_pct', 45)
                ->missing('leadFunnel')
                ->has('monthlyTrend', 1)
                ->has('dailyTrend', 1)
                ->where('dailyTrend.0.date', '2026-11-10')
                ->where('dailyTrend.0.order_count', 1)
                ->where('dailyTrend.0.revenue', 600)
                ->where('dailyTrend.0.profit', 270)
                ->has('topPlants', 1)
                ->has('topCustomers', 1)
                ->has('exportHistory', 5)
                ->where('exportHistoryTotal', 7)
            );

        $this->actingAs($user)
            ->post('/reports/export', ['report_type' => 'Sales Transactions Report'])
            ->assertSessionHas('success');

        $latest = ExportHistory::orderByDesc('id')->firstOrFail();

        $this->actingAs($user)
            ->get("/reports/exports/{$latest->id}/download")
            ->assertStatus(200)
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $this->actingAs($user)
            ->post('/reports/export', ['report_type' => 'Customer Report'])
            ->assertSessionHas('success');

        $customerExport = ExportHistory::where('report_type', 'Customer Report')->orderByDesc('id')->firstOrFail();
        $customerCsv = $this->actingAs($user)
            ->get("/reports/exports/{$customerExport->id}/download")
            ->assertStatus(200)
            ->getContent();

        $this->assertStringContainsString('Orders Count', $customerCsv);
        $this->assertStringContainsString('Maria', $customerCsv);
        $this->assertStringNotContainsString('Lead Status', $customerCsv);
    }

    public function test_reports_provide_daily_weekly_monthly_and_yearly_trends_and_trend_csv_export(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);

        $class = Classification::create(['name' => 'Grafted']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Mango',
            'price' => 300,
            'cost_price' => 100,
            'stock_quantity' => 50,
        ]);
        $customer = Customer::create([
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'lead_status' => 'converted',
        ]);

        // Order 1: Year 2025, November (ISO week 46: 2025-11-10 Mon)
        $o1 = Order::create([
            'customer_id' => $customer->id,
            'ordered_at' => '2025-11-10',
            'status' => 'delivered',
            'price_type' => 'retail',
            'order_discount' => 0,
            'commission_amount' => 0,
        ]);
        OrderItem::create([
            'order_id' => $o1->id,
            'plant_id' => $plant->id,
            'quantity' => 1,
            'unit_price' => 300,
            'cost_price' => 100,
        ]);

        // Order 2: Year 2026, week 49 (2026-11-30 Mon)
        $o2 = Order::create([
            'customer_id' => $customer->id,
            'ordered_at' => '2026-11-30',
            'status' => 'delivered',
            'price_type' => 'retail',
            'order_discount' => 0,
            'commission_amount' => 20,
        ]);
        OrderItem::create([
            'order_id' => $o2->id,
            'plant_id' => $plant->id,
            'quantity' => 2,
            'unit_price' => 300,
            'cost_price' => 100,
        ]);

        // Order 3: Year 2026, same ISO week 49 as Order 2 (2026-12-02 Wed, cross-month week!)
        $o3 = Order::create([
            'customer_id' => $customer->id,
            'ordered_at' => '2026-12-02',
            'status' => 'delivered',
            'price_type' => 'retail',
            'order_discount' => 50,
            'commission_amount' => 0,
        ]);
        OrderItem::create([
            'order_id' => $o3->id,
            'plant_id' => $plant->id,
            'quantity' => 1,
            'unit_price' => 300,
            'cost_price' => 100,
        ]);

        $this->actingAs($user)
            ->get('/reports')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Index')
                ->has('dailyTrend', 3)
                ->has('weeklyTrend', 2)
                ->where('weeklyTrend.0.week', '2025-W46')
                ->where('weeklyTrend.0.revenue', 300)
                ->where('weeklyTrend.1.week', '2026-W49')
                ->where('weeklyTrend.1.order_count', 2)
                ->where('weeklyTrend.1.units_sold', 3)
                ->where('weeklyTrend.1.revenue', 850)
                ->where('weeklyTrend.1.profit', 530)
                ->has('monthlyTrend', 3)
                ->where('monthlyTrend.0.month', '2025-11')
                ->where('monthlyTrend.1.month', '2026-11')
                ->where('monthlyTrend.2.month', '2026-12')
                ->has('yearlyTrend', 2)
                ->where('yearlyTrend.0.year', '2025')
                ->where('yearlyTrend.0.revenue', 300)
                ->where('yearlyTrend.1.year', '2026')
                ->where('yearlyTrend.1.order_count', 2)
                ->where('yearlyTrend.1.revenue', 850)
                ->where('yearlyTrend.1.profit', 530)
            );

        $this->actingAs($user)
            ->post('/reports/export', [
                'report_type' => 'Sales Trend Report',
                'trend_period' => 'weekly',
            ])
            ->assertSessionHas('success');

        $latest = ExportHistory::orderByDesc('id')->firstOrFail();
        $this->assertSame('Sales Trend Report', $latest->report_type);
        $this->assertStringStartsWith('sales_trend_weekly_', $latest->file_name);

        $download = $this->actingAs($user)
            ->get("/reports/exports/{$latest->id}/download")
            ->assertStatus(200)
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $csv = $download->getContent();
        $this->assertStringContainsString('Period,Orders,"Units Sold","Net Revenue (PHP)","Net Profit (PHP)","Margin (%)"', $csv);
        $this->assertStringContainsString('2026-W49', $csv);
    }

    public function test_reports_include_restock_supplier_and_delivery_analytics_plus_csv_exports(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);

        $cat = Classification::create(['name' => 'Grafted']);
        $mango = Plant::create(['classification_id' => $cat->id, 'name' => 'Guimaras Mango', 'price' => 250, 'cost_price' => 100, 'stock_quantity' => 10]);
        $lime = Plant::create(['classification_id' => $cat->id, 'name' => 'Calamansi M', 'price' => 80, 'cost_price' => 38, 'stock_quantity' => 20]);
        $rhose = Supplier::create(['name' => 'Rhose Lat', 'location' => 'Batangas', 'status' => 'active']);
        $partner = Supplier::create(['name' => 'Partner B', 'status' => 'active']);

        // 1. Stock-added restock + 1 history-only past restock
        $r1 = Restock::create([
            'restocked_at' => '2026-12-08',
            'supplier_id' => $rhose->id,
            'source' => 'Rhose Lat',
            'stock_applied' => true,
            'total_units' => 10,
            'total_cost' => 750,
        ]);
        RestockItem::create([
            'restock_id' => $r1->id,
            'plant_id' => $mango->id,
            'quantity' => 10,
            'unit_cost' => 75,
            'line_total' => 750,
            'previous_stock' => 0,
            'new_stock' => 10,
        ]);

        $r2 = Restock::create([
            'restocked_at' => '2026-11-15',
            'supplier_id' => $partner->id,
            'source' => 'Partner B',
            'stock_applied' => false,
            'total_units' => 5,
            'total_cost' => 200,
        ]);
        RestockItem::create([
            'restock_id' => $r2->id,
            'plant_id' => $lime->id,
            'quantity' => 5,
            'unit_cost' => 40,
            'line_total' => 200,
        ]);

        // 2. Deliveries: 1 completed (Albay, 2 orders, 5 plants with 2 externally sourced), 1 scheduled (Camarines Sur)
        $cust1 = Customer::create(['first_name' => 'Ana', 'last_name' => 'Cruz', 'lead_status' => 'converted']);
        $d1 = Delivery::create([
            'delivery_date' => '2026-12-08',
            'area' => 'Albay',
            'driver_fee' => 100,
            'other_expenses' => 50,
            'status' => 'completed',
        ]);
        $o1 = Order::create([
            'customer_id' => $cust1->id, 'delivery_id' => $d1->id, 'ordered_at' => '2026-12-08',
            'status' => 'delivered', 'price_type' => 'retail', 'commission_amount' => 40,
        ]);
        OrderItem::create(['order_id' => $o1->id, 'plant_id' => $mango->id, 'quantity' => 3, 'unit_price' => 250, 'cost_price' => 100]);
        $o2 = Order::create([
            'customer_id' => $cust1->id, 'delivery_id' => $d1->id, 'ordered_at' => '2026-12-08',
            'status' => 'delivered', 'price_type' => 'retail', 'commission_amount' => 10,
        ]);
        OrderItem::create(['order_id' => $o2->id, 'plant_id' => $lime->id, 'quantity' => 2, 'unit_price' => 80, 'cost_price' => 38]);
        DeliverySourcingItem::create([
            'delivery_id' => $d1->id, 'plant_id' => $mango->id, 'supplier_id' => $rhose->id,
            'quantity' => 2, 'unit_cost' => 75, 'line_total' => 150,
        ]);

        $d2 = Delivery::create(['delivery_date' => '2026-12-10', 'area' => 'Camarines Sur', 'status' => 'scheduled']);
        $o3 = Order::create([
            'customer_id' => $cust1->id, 'delivery_id' => $d2->id, 'ordered_at' => '2026-12-10',
            'status' => 'waiting_delivery', 'price_type' => 'retail', 'commission_amount' => 0,
        ]);
        OrderItem::create(['order_id' => $o3->id, 'plant_id' => $lime->id, 'quantity' => 5, 'unit_price' => 80, 'cost_price' => 38]);

        // All mode checks
        $this->actingAs($user)
            ->get('/reports?tab=restocks')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Index')
                ->where('activeTab', 'restocks')
                ->where('restockAnalytics.summary.batch_count', 2)
                ->where('restockAnalytics.summary.total_units', 15)
                ->where('restockAnalytics.summary.total_restock_spend', 950)
                ->where('restockAnalytics.summary.delivery_sourcing_spend', 150)
                ->where('restockAnalytics.summary.combined_supplier_spend', 1100)
                ->where('restockAnalytics.bySupplier.0.supplier_name', 'Rhose Lat')
                ->where('restockAnalytics.bySupplier.0.total_spend', 900)
                ->where('restockAnalytics.topPlants.0.name', 'Guimaras Mango')
                ->where('deliveryAnalytics.summary.total_trips', 2)
                ->where('deliveryAnalytics.summary.completed_trips', 1)
                ->where('deliveryAnalytics.summary.scheduled_trips', 1)
                ->where('deliveryAnalytics.summary.avg_orders_per_trip', 1.5)
                ->where('deliveryAnalytics.summary.own_stock_plants', 8)
                ->where('deliveryAnalytics.summary.sourced_plants', 2)
                ->where('deliveryAnalytics.summary.total_driver_fees', 100)
                ->where('deliveryAnalytics.summary.total_other_expenses', 50)
                ->where('deliveryAnalytics.summary.total_delivery_costs', 150)
                ->where('deliveryAnalytics.byArea.0.area', 'Albay')
            );

        // History-only restock mode filter
        $this->actingAs($user)
            ->get('/reports?tab=restocks&restock_mode=history_only')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('restockAnalytics.summary.batch_count', 1)
                ->where('restockAnalytics.summary.total_units', 5)
                ->where('restockAnalytics.summary.total_restock_spend', 200)
            );

        // Export Restock Report CSV
        $this->actingAs($user)
            ->post('/reports/export', ['report_type' => 'Restock Report', 'restock_mode' => 'all'])
            ->assertSessionHas('success');
        $restockExport = ExportHistory::orderByDesc('id')->firstOrFail();
        $restockCsv = $this->actingAs($user)->get("/reports/exports/{$restockExport->id}/download")->getContent();
        $this->assertStringContainsString('"Restock ID",Date,Mode,"Supplier / Source",Plant', $restockCsv);
        $this->assertStringContainsString('Rhose Lat', $restockCsv);

        // Export Delivery Trips Report CSV
        $this->actingAs($user)
            ->post('/reports/export', ['report_type' => 'Delivery Trips Report'])
            ->assertSessionHas('success');
        $deliveryExport = ExportHistory::orderByDesc('id')->firstOrFail();
        $deliveryCsv = $this->actingAs($user)->get("/reports/exports/{$deliveryExport->id}/download")->getContent();
        $this->assertStringContainsString('"Trip ID","Delivery Date",Area,Status,Driver', $deliveryCsv);
        $this->assertStringContainsString('"Driver Fee (PHP)","Other Expenses (PHP)","Net Profit (PHP)"', $deliveryCsv);
        $this->assertStringNotContainsString('Commissions (PHP)', $deliveryCsv);
        $this->assertStringContainsString('Albay', $deliveryCsv);
        $this->assertStringContainsString('Camarines Sur', $deliveryCsv);
    }
}

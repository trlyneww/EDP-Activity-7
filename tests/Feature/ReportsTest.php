<?php

namespace Tests\Feature;

use App\Models\Classification;
use App\Models\Customer;
use App\Models\ExportHistory;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Plant;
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
                ->where('leadFunnel.converted', 1)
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
}

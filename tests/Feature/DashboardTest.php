<?php

namespace Tests\Feature;

use App\Models\Classification;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Personnel;
use App\Models\Plant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_dashboard_computes_kpis_and_handles_undated_orders(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);

        $class = Classification::create(['name' => 'Ornamental']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Monstera',
            'price' => 500,
            'cost_price' => 200,
            'stock_quantity' => 3,
        ]);
        $customer = Customer::create([
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'lead_status' => 'active',
        ]);
        $personnel = Personnel::create([
            'first_name' => 'Alex',
            'last_name' => 'Reyes',
            'status' => 'active',
        ]);

        $order1 = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $personnel->id,
            'ordered_at' => '2026-11-15',
            'status' => 'delivered',
            'order_discount' => 50,
            'price_type' => 'retail',
            'commission_amount' => 100,
            'commission_rate' => 0.10,
        ]);
        OrderItem::create([
            'order_id' => $order1->id,
            'plant_id' => $plant->id,
            'quantity' => 2,
            'unit_price' => 500,
            'cost_price' => 200,
        ]);

        $order2 = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $personnel->id,
            'ordered_at' => 'N/A',
            'status' => 'will_order',
            'order_discount' => 0,
            'price_type' => 'retail',
            'commission_amount' => 0,
            'commission_rate' => 0.10,
        ]);
        OrderItem::create([
            'order_id' => $order2->id,
            'plant_id' => $plant->id,
            'quantity' => 1,
            'unit_price' => 500,
            'cost_price' => 200,
        ]);

        $this->actingAs($user)
            ->get('/')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('analytics.active_status', 'delivered')
                ->where('analytics.is_realized_view', true)
                ->where('analytics.kpis.total_orders', 1)
                ->where('analytics.kpis.gross_revenue', 1000)
                ->where('analytics.kpis.net_revenue', 950)
                ->where('analytics.kpis.net_profit', 450)
                ->where('analytics.kpis.pipeline_value', 500)
                ->where('analytics.kpis.pending_orders_count', 1)
                ->where('analytics.kpis.low_stock_count', 1)
                ->where('analytics.undated_orders_count', 0)
                ->has('analytics.monthly_trend', 1)
                ->where('analytics.monthly_trend.0.month', '2026-11')
                ->has('analytics.daily_trend', 1)
                ->where('analytics.daily_trend.0.date', '2026-11-15')
                ->has('analytics.weekly_trend', 1)
                ->where('analytics.weekly_trend.0.week', '2026-W46')
                ->has('analytics.yearly_trend', 1)
                ->where('analytics.yearly_trend.0.year', '2026')
            );

        $this->actingAs($user)
            ->get('/?status=will_order')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('analytics.active_status', 'will_order')
                ->where('analytics.is_realized_view', false)
                ->where('analytics.kpis.total_orders', 1)
                ->where('analytics.kpis.net_revenue', 500)
                ->where('analytics.undated_orders_count', 1)
            );
    }
}

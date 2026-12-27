<?php

namespace Tests\Feature;

use App\Models\Classification;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Order;
use App\Models\Personnel;
use App\Models\Plant;
use App\Models\User;
use App\Services\DeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ExpenseTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(): User
    {
        return User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
    }

    public function test_expense_categories_and_general_daily_expenses_reflect_in_dashboard_and_reports(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Grafted']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Calamansi',
            'price' => 200,
            'cost_price' => 80,
            'stock_quantity' => 10,
        ]);
        $customer = Customer::create([
            'first_name' => 'Ana',
            'last_name' => 'Cruz',
            'address' => 'Albay, Legazpi',
            'lead_status' => 'converted',
        ]);
        $order = Order::create([
            'customer_id' => $customer->id,
            'ordered_at' => '2026-12-11',
            'status' => 'delivered',
            'price_type' => 'retail',
            'commission_amount' => 0,
        ]);
        $order->items()->create([
            'plant_id' => $plant->id,
            'quantity' => 5,
            'unit_price' => 200,
            'cost_price' => 80,
        ]);

        // Visit /expenses -> default categories are seeded and page loads cleanly
        $this->actingAs($user)
            ->get('/expenses')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Expenses/Index')
                ->has('categories', count(ExpenseCategory::DEFAULT_CATEGORIES))
            );

        // Create a custom category and reject duplicate
        $this->actingAs($user)
            ->post('/expenses/categories', ['name' => 'Fertilizers'])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('expense_categories', ['name' => 'Fertilizers']);

        $this->actingAs($user)
            ->post('/expenses/categories', ['name' => 'fertilizers'])
            ->assertSessionHasErrors('name');

        $fertilizerCat = ExpenseCategory::where('name', 'Fertilizers')->firstOrFail();

        // Log a general daily expense (not linked to any delivery)
        $this->actingAs($user)
            ->post('/expenses', [
                'expense_date' => '2026-12-11',
                'expense_category_id' => $fertilizerCat->id,
                'delivery_id' => null,
                'amount' => 150,
                'description' => 'Organic fertilizer bags',
            ])
            ->assertSessionHas('success');

        $this->assertDatabaseHas('expenses', [
            'expense_category_id' => $fertilizerCat->id,
            'delivery_id' => null,
            'amount' => 150,
            'description' => 'Organic fertilizer bags',
        ]);

        // Order gross profit = (200 - 80) * 5 = 600; minus 150 general expense = 450 net profit
        $this->actingAs($user)
            ->get('/')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('analytics.kpis.total_general_expenses', 150)
                ->where('analytics.kpis.net_profit', 450)
            );

        // Reports respects date filtering for general daily expenses
        $this->actingAs($user)
            ->get('/reports?date_from=2026-12-11&date_to=2026-12-11')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Index')
                ->where('summary.general_expenses', 150)
                ->where('summary.net_profit', 450)
            );

        // CSV export succeeds
        $this->actingAs($user)
            ->get('/expenses/export/csv')
            ->assertStatus(200)
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
    }

    public function test_delivery_expenses_sync_to_trip_history_and_completed_profit_without_altering_commissions(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Grafted']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Rambutan',
            'price' => 250,
            'cost_price' => 100,
            'stock_quantity' => 10,
        ]);
        $handler = Personnel::create([
            'first_name' => 'Liza',
            'last_name' => 'Reyes',
            'role' => 'sales_handler',
            'default_commission_rate' => 0.10,
            'status' => 'active',
        ]);
        $customer = Customer::create([
            'first_name' => 'Marco',
            'last_name' => 'Diaz',
            'address' => 'Albay, Daraga',
            'lead_status' => 'converted',
        ]);
        $order = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $handler->id,
            'ordered_at' => '2026-12-11',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
            'commission_rate' => 0.10,
        ]);
        $order->items()->create([
            'plant_id' => $plant->id,
            'quantity' => 4,
            'unit_price' => 250,
            'cost_price' => 100,
        ]);

        // Schedule and complete delivery with driver_fee=200 and flat other_expenses=100
        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-12-11',
                'area' => 'Albay',
                'status' => 'completed',
                'driver_fee' => 200,
                'other_expenses' => 100,
                'order_ids' => [$order->id],
            ])
            ->assertRedirect('/orders?tab=deliveries');

        $delivery = Delivery::firstOrFail();
        $order->refresh();

        // Plant GP = (250 - 100) * 4 = 600; commission is tied strictly to order profit (ignores delivery costs): 10% * 600 = 60
        $this->assertEquals(60.0, (float) $order->commission_amount);
        $this->assertEquals(100.0, (float) $delivery->other_expenses);

        // Flat other_expenses recorded on trip creation is automatically preserved in expenses history
        $this->assertCount(1, $delivery->expenses);

        $fuelCat = ExpenseCategory::where('name', 'Fuel / Gas')->firstOrFail();

        // Add another itemized expense to this completed trip via POST /expenses
        $this->actingAs($user)
            ->post('/expenses', [
                'expense_date' => '2026-12-11',
                'expense_category_id' => $fuelCat->id,
                'delivery_id' => $delivery->id,
                'amount' => 150,
                'description' => 'Diesel top-up',
            ])
            ->assertSessionHas('success');

        $delivery->refresh();
        $order->refresh();

        // other_expenses updated to 100 + 150 = 250, total_profit updated, commission stayed tied to order at 60
        $this->assertEquals(250.0, (float) $delivery->other_expenses);
        $this->assertEquals(60.0, (float) $order->commission_amount);

        $trips = app(DeliveryService::class)->listDeliveries();
        $this->assertCount(2, $trips[0]['expenses']);
        // 600 GP - 200 driver_fee - 250 other_expenses = 150 (commissions are kept out of delivery trip summaries)
        $this->assertEquals(150.0, $trips[0]['total_profit']);

        // Edit the added fuel expense from 150 -> 200
        $fuelExpense = Expense::where('description', 'Diesel top-up')->firstOrFail();
        $this->actingAs($user)
            ->put("/expenses/{$fuelExpense->id}", [
                'expense_date' => '2026-12-11',
                'expense_category_id' => $fuelCat->id,
                'delivery_id' => $delivery->id,
                'amount' => 200,
                'description' => 'Diesel top-up adjusted',
            ])
            ->assertSessionHas('success');

        $this->assertEquals(300.0, (float) $delivery->fresh()->other_expenses);
        $this->assertEquals(60.0, (float) $order->fresh()->commission_amount);

        // Delete the fuel expense -> syncs back to 100
        $this->actingAs($user)
            ->delete("/expenses/{$fuelExpense->id}")
            ->assertSessionHas('success');

        $this->assertEquals(100.0, (float) $delivery->fresh()->other_expenses);
    }

    public function test_custom_expense_category_returns_in_sorted_inertia_props_and_rejects_blank_names(): void
    {
        $user = $this->createUser();

        // Reject whitespace-only category names
        $this->actingAs($user)
            ->from('/expenses')
            ->post('/expenses/categories', ['name' => '   '])
            ->assertRedirect('/expenses')
            ->assertSessionHasErrors('name');

        // Creating a custom category from /expenses redirects back and returns it sorted before "Other"
        $this->actingAs($user)
            ->from('/expenses')
            ->post('/expenses/categories', ['name' => 'Zebra Supplies'])
            ->assertRedirect('/expenses')
            ->assertSessionHas('success');

        $this->actingAs($user)
            ->get('/expenses')
            ->assertStatus(200)
            ->assertInertia(function (Assert $page): void {
                $page->component('Expenses/Index');
                $categories = $page->toArray()['props']['categories'];
                $names = array_column($categories, 'name');
                $this->assertContains('Zebra Supplies', $names);
                $this->assertSame('Other', end($names));
            });
    }

    public function test_trend_series_include_non_double_counted_expenses_expense_only_periods_and_filters(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Grafted']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Lanzones',
            'price' => 300,
            'cost_price' => 100,
            'stock_quantity' => 20,
        ]);
        $customer = Customer::create([
            'first_name' => 'Ben',
            'last_name' => 'Santos',
            'address' => 'Albay, Legazpi',
            'lead_status' => 'converted',
        ]);

        // Delivered order on 2026-12-10: rev 600, cost 200, gross profit 400
        $deliveredOrder = Order::create([
            'customer_id' => $customer->id,
            'ordered_at' => '2026-12-10',
            'status' => 'delivered',
            'price_type' => 'retail',
            'commission_amount' => 0,
        ]);
        $deliveredOrder->items()->create([
            'plant_id' => $plant->id,
            'quantity' => 2,
            'unit_price' => 300,
            'cost_price' => 100,
        ]);

        // Pipeline order on 2026-12-10 (waiting_delivery)
        $pipelineOrder = Order::create([
            'customer_id' => $customer->id,
            'ordered_at' => '2026-12-10',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
            'commission_amount' => 0,
        ]);
        $pipelineOrder->items()->create([
            'plant_id' => $plant->id,
            'quantity' => 1,
            'unit_price' => 300,
            'cost_price' => 100,
        ]);

        // Completed delivery on 2026-12-10 with driver_fee=120 and other_expenses=80 (linked expense row should NOT double-count)
        $delivery = Delivery::create([
            'delivery_date' => '2026-12-10',
            'area' => 'Albay',
            'status' => 'completed',
            'driver_fee' => 120,
            'other_expenses' => 80,
        ]);
        $cat = ExpenseCategory::firstOrCreate(['name' => 'Fuel / Gas']);
        Expense::create([
            'expense_date' => '2026-12-10',
            'expense_category_id' => $cat->id,
            'delivery_id' => $delivery->id,
            'amount' => 80,
            'description' => 'Linked trip fuel',
        ]);

        // General daily expense on 2026-12-10 (50) -> total Dec 10 expenses = 120 + 80 + 50 = 250; profit = 400 - 250 = 150
        Expense::create([
            'expense_date' => '2026-12-10',
            'expense_category_id' => $cat->id,
            'delivery_id' => null,
            'amount' => 50,
            'description' => 'Morning supplies',
        ]);

        // Expense-only day on 2026-12-22 (0 orders, 90 general expense) -> profit = -90
        Expense::create([
            'expense_date' => '2026-12-22',
            'expense_category_id' => $cat->id,
            'delivery_id' => null,
            'amount' => 90,
            'description' => 'Pot restock',
        ]);

        // Dashboard reflects both days, weekly rollup, monthly rollup, and yearly rollup
        $this->actingAs($user)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('analytics.kpis.net_revenue', 600)
                ->where('analytics.kpis.total_delivery_costs', 200)
                ->where('analytics.kpis.total_general_expenses', 140)
                ->where('analytics.kpis.net_profit', 60)
                ->has('analytics.daily_trend', 2)
                ->where('analytics.daily_trend.0.date', '2026-12-10')
                ->where('analytics.daily_trend.0.order_count', 1)
                ->where('analytics.daily_trend.0.revenue', 600)
                ->where('analytics.daily_trend.0.expenses', 250)
                ->where('analytics.daily_trend.0.profit', 150)
                ->where('analytics.daily_trend.1.date', '2026-12-22')
                ->where('analytics.daily_trend.1.order_count', 0)
                ->where('analytics.daily_trend.1.revenue', 0)
                ->where('analytics.daily_trend.1.expenses', 90)
                ->where('analytics.daily_trend.1.profit', -90)
                ->has('analytics.weekly_trend', 2)
                ->where('analytics.weekly_trend.0.expenses', 250)
                ->where('analytics.weekly_trend.0.profit', 150)
                ->where('analytics.weekly_trend.1.expenses', 90)
                ->where('analytics.weekly_trend.1.profit', -90)
                ->has('analytics.monthly_trend', 1)
                ->where('analytics.monthly_trend.0.month', '2026-12')
                ->where('analytics.monthly_trend.0.expenses', 340)
                ->where('analytics.monthly_trend.0.profit', 60)
                ->has('analytics.yearly_trend', 1)
                ->where('analytics.yearly_trend.0.year', '2026')
                ->where('analytics.yearly_trend.0.expenses', 340)
                ->where('analytics.yearly_trend.0.profit', 60)
            );

        // Reports date filter isolates only the expense-only day when filtered to 2026-12-22
        $this->actingAs($user)
            ->get('/reports?date_from=2026-12-22&date_to=2026-12-22')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.net_revenue', 0)
                ->where('summary.delivery_costs', 0)
                ->where('summary.general_expenses', 90)
                ->where('summary.net_profit', -90)
                ->has('dailyTrend', 1)
                ->where('dailyTrend.0.date', '2026-12-22')
                ->where('dailyTrend.0.expenses', 90)
                ->where('dailyTrend.0.profit', -90)
                ->has('monthlyTrend', 1)
                ->where('monthlyTrend.0.expenses', 90)
                ->where('monthlyTrend.0.profit', -90)
            );

        // Non-delivered pipeline view reports 0 expenses and omits expense-only periods
        $this->actingAs($user)
            ->get('/reports?status=waiting_delivery')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('dailyTrend', 1)
                ->where('dailyTrend.0.date', '2026-12-10')
                ->where('dailyTrend.0.revenue', 300)
                ->where('dailyTrend.0.expenses', 0)
                ->where('dailyTrend.0.profit', 200)
            );
    }

    public function test_categorized_trip_expenses_on_schedule_complete_and_single_order_delivery(): void
    {
        $user = $this->createUser();
        app(\App\Services\ExpenseService::class)->ensureDefaultCategories();
        $fuel = ExpenseCategory::where('name', 'Fuel / Gas')->firstOrFail();
        $food = ExpenseCategory::where('name', 'Meals')->firstOrFail();
        $toll = ExpenseCategory::where('name', 'Tolls & Parking')->firstOrFail();

        $class = Classification::create(['name' => 'Grafted']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Chico',
            'price' => 200,
            'cost_price' => 80,
            'stock_quantity' => 20,
        ]);
        $customer = Customer::create([
            'first_name' => 'Ben',
            'last_name' => 'Reyes',
            'address' => 'Albay, Legazpi',
        ]);
        $driver = Personnel::create([
            'first_name' => 'Dan',
            'last_name' => 'Driver',
            'role' => 'driver',
            'default_trip_fee' => 1000,
            'status' => 'active',
        ]);
        $order1 = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $driver->id,
            'ordered_at' => '2026-12-27',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $order1->items()->create([
            'plant_id' => $plant->id,
            'quantity' => 2,
            'unit_price' => 200,
            'cost_price' => 80,
        ]);

        // 1. Scheduling a delivery with itemized categorized expenses
        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-12-28',
                'area' => 'Albay',
                'personnel_id' => $driver->id,
                'driver_fee' => 1000,
                'status' => 'scheduled',
                'order_ids' => [$order1->id],
                'expenses' => [
                    ['expense_category_id' => $fuel->id, 'amount' => 350, 'description' => 'Gas'],
                    ['expense_category_id' => $food->id, 'amount' => 150, 'description' => 'Lunch'],
                ],
            ])
            ->assertSessionHas('success');

        $delivery = Delivery::firstOrFail();
        $this->assertEquals(500.0, (float) $delivery->other_expenses);
        $this->assertSame(2, $delivery->expenses()->count());
        $this->assertDatabaseHas('expenses', [
            'delivery_id' => $delivery->id,
            'expense_category_id' => $fuel->id,
            'amount' => 350,
            'description' => 'Gas',
        ]);

        // 2. Completing a scheduled delivery syncs updated itemized expenses without duplicating
        $this->actingAs($user)
            ->post("/deliveries/{$delivery->id}/complete", [
                'delivery_date' => '2026-12-28',
                'driver_fee' => 1000,
                'expenses' => [
                    ['expense_category_id' => $fuel->id, 'amount' => 400, 'description' => 'Full gas'],
                    ['expense_category_id' => $toll->id, 'amount' => 80, 'description' => 'Bridge toll'],
                ],
            ])
            ->assertSessionHas('success');

        $delivery->refresh();
        $this->assertEquals(480.0, (float) $delivery->other_expenses);
        $this->assertSame(2, $delivery->expenses()->count());
        $this->assertDatabaseHas('expenses', [
            'delivery_id' => $delivery->id,
            'expense_category_id' => $toll->id,
            'amount' => 80,
            'description' => 'Bridge toll',
        ]);
        $this->assertDatabaseMissing('expenses', [
            'delivery_id' => $delivery->id,
            'expense_category_id' => $food->id,
        ]);

        // 3. Single-order Mark Delivered saves categorized expenses
        $order2 = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $driver->id,
            'ordered_at' => '2026-12-27',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $order2->items()->create([
            'plant_id' => $plant->id,
            'quantity' => 1,
            'unit_price' => 200,
            'cost_price' => 80,
        ]);

        $this->actingAs($user)
            ->patch("/orders/{$order2->id}/status", [
                'status' => 'delivered',
                'record_delivery' => true,
                'delivery_date' => '2026-12-28',
                'area' => 'Albay',
                'personnel_id' => $driver->id,
                'driver_fee' => 200,
                'expenses' => [
                    ['expense_category_id' => $fuel->id, 'amount' => 120, 'description' => 'Short trip fuel'],
                ],
            ])
            ->assertSessionHas('success');

        $order2->refresh();
        $singleTrip = Delivery::findOrFail($order2->delivery_id);
        $this->assertEquals(120.0, (float) $singleTrip->other_expenses);
        $this->assertSame(1, $singleTrip->expenses()->count());
        $this->assertDatabaseHas('expenses', [
            'delivery_id' => $singleTrip->id,
            'expense_category_id' => $fuel->id,
            'amount' => 120,
            'description' => 'Short trip fuel',
        ]);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Classification;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Personnel;
use App\Models\Plant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PersonnelTest extends TestCase
{
    use RefreshDatabase;

    public function test_personnel_crud_roles_rate_preview_and_date_filtered_earnings(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);

        // Create Sales Handler, Driver (default trip fee 1000), and Family Helper
        $this->actingAs($user)
            ->post('/personnel', [
                'first_name' => 'Blanidel',
                'last_name' => 'Tuazon',
                'role' => 'sales_handler',
                'default_commission_rate' => 0.10,
                'status' => 'active',
            ])
            ->assertSessionHas('success');

        $this->actingAs($user)
            ->post('/personnel', [
                'first_name' => 'Marco',
                'last_name' => 'Diaz',
                'role' => 'driver',
                'contact_no' => '09182223333',
                'email' => 'marco@example.com',
                'status' => 'active',
            ])
            ->assertSessionHas('success');

        $this->actingAs($user)
            ->post('/personnel', [
                'first_name' => 'CJ',
                'last_name' => 'Tuazon',
                'role' => 'family_helper',
                'status' => 'active',
            ])
            ->assertSessionHas('success');

        $blay = Personnel::where('first_name', 'Blanidel')->firstOrFail();
        $marco = Personnel::where('first_name', 'Marco')->firstOrFail();
        $cj = Personnel::where('first_name', 'CJ')->firstOrFail();

        $this->assertSame('sales_handler', $blay->role);
        $this->assertEquals(0.10, (float) $blay->default_commission_rate);
        $this->assertSame('driver', $marco->role);
        $this->assertEquals(1000.0, (float) $marco->default_trip_fee);
        $this->assertSame('family_helper', $cj->role);
        $this->assertEquals(0.0, (float) $cj->default_commission_rate);

        // Update Marco status/info
        $this->actingAs($user)
            ->put("/personnel/{$marco->id}", [
                'first_name' => 'Marco',
                'last_name' => 'Diaz',
                'role' => 'driver',
                'default_trip_fee' => 1200,
                'status' => 'active',
            ])
            ->assertSessionHas('success');
        $this->assertEquals(1200.0, (float) $marco->fresh()->default_trip_fee);

        // Update Blay default rate via simulator endpoint
        $this->actingAs($user)
            ->patch("/personnel/{$blay->id}/rate", ['default_commission_rate' => 0.12])
            ->assertSessionHas('success');
        $this->assertEquals(0.12, (float) $blay->fresh()->default_commission_rate);

        $class = Classification::create(['name' => 'Grafted']);
        $plant = Plant::create(['classification_id' => $class->id, 'name' => 'Mango', 'price' => 300, 'cost_price' => 100, 'stock_quantity' => 50]);
        $customer = Customer::create(['first_name' => 'Bea', 'lead_status' => 'converted']);

        $o1 = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $blay->id,
            'ordered_at' => '2026-12-01',
            'status' => 'delivered',
            'price_type' => 'retail',
            'commission_amount' => 48,
        ]);
        $o1->items()->create(['plant_id' => $plant->id, 'quantity' => 2, 'unit_price' => 300, 'cost_price' => 100]);

        $trip = \App\Models\Delivery::create([
            'delivery_date' => '2026-12-01',
            'area' => 'Albay',
            'personnel_id' => $marco->id,
            'driver_fee' => 1000,
            'other_expenses' => 150,
            'status' => 'completed',
        ]);

        // Date-filtered earnings check
        $this->actingAs($user)
            ->get('/personnel?date_from=2026-12-01&date_to=2026-12-05')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Personnel/Index')
                ->where('summary.total_driver_fees', 1000)
                ->where('summary.total_commissions', 48)
                ->where('summary.total_earnings', 1048)
                ->where('personnel.0.full_name', 'Marco Diaz')
                ->where('personnel.0.driver_fee_total', 1000)
                ->where('personnel.0.trips_count', 1)
                ->where('personnel.1.full_name', 'Blanidel Tuazon')
                ->where('personnel.1.eligible_profit', 400)
                ->where('personnel.1.commission_total', 48)
            );

        // Date range outside Dec 1 yields zero earnings
        $this->actingAs($user)
            ->get('/personnel?date_from=2026-12-02&date_to=2026-12-05')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.total_earnings', 0)
            );

        // Remove CJ
        $this->actingAs($user)
            ->delete("/personnel/{$cj->id}")
            ->assertSessionHas('success');
        $this->assertDatabaseMissing('personnel', ['id' => $cj->id]);
    }

    public function test_personnel_supports_column_sorting(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
        $class = Classification::create(['name' => 'Trees']);
        $plant = Plant::create(['classification_id' => $class->id, 'name' => 'Narra', 'price' => 200, 'stock_quantity' => 50]);
        $customer = Customer::create(['first_name' => 'Bea', 'lead_status' => 'converted']);

        $zara = Personnel::create(['first_name' => 'Zara', 'last_name' => 'Vega', 'status' => 'active']);
        $alex = Personnel::create(['first_name' => 'Alex', 'last_name' => 'Roa', 'status' => 'inactive']);

        $order = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $zara->id,
            'ordered_at' => '2026-12-03',
            'status' => 'delivered',
            'price_type' => 'retail',
            'commission_amount' => 40,
        ]);
        $order->items()->create(['plant_id' => $plant->id, 'quantity' => 2, 'unit_price' => 200]);

        $this->actingAs($user)
            ->get('/personnel?sort=name&dir=asc')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Personnel/Index')
                ->where('filters.sort', 'name')
                ->where('filters.dir', 'asc')
                ->where('personnel.0.first_name', 'Alex')
                ->where('personnel.1.first_name', 'Zara')
            );

        $this->actingAs($user)
            ->get('/personnel?sort=net_sales&dir=desc')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('personnel.0.first_name', 'Zara')
                ->where('personnel.1.first_name', 'Alex')
            );

        $this->actingAs($user)
            ->get('/personnel?sort=orders_count&dir=desc')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('personnel.0.first_name', 'Zara')
            );
    }

    public function test_can_update_personnel_status_via_patch(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
        $person = Personnel::create(['first_name' => 'Marco', 'last_name' => 'Diaz', 'status' => 'active']);

        $this->actingAs($user)
            ->patch("/personnel/{$person->id}/status", ['status' => 'inactive'])
            ->assertSessionHas('success');

        $this->assertSame('inactive', $person->fresh()->status);

        $this->actingAs($user)
            ->patch("/personnel/{$person->id}/status", ['status' => 'suspended'])
            ->assertSessionHasErrors('status');

        $this->assertSame('inactive', $person->fresh()->status);
    }

    public function test_personnel_earnings_profile_shows_primary_secondary_commissions_driver_trips_monthly_breakdown_and_csv_export(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);

        $seller = Personnel::create([
            'first_name' => 'Blanidel',
            'last_name' => 'Tuazon',
            'role' => 'sales_handler',
            'default_commission_rate' => 0.10,
            'status' => 'active',
        ]);
        $attendant = Personnel::create([
            'first_name' => 'CJ',
            'last_name' => 'Tuazon',
            'role' => 'sales_handler',
            'default_commission_rate' => 0.05,
            'status' => 'active',
        ]);
        $driver = Personnel::create([
            'first_name' => 'Kuya',
            'last_name' => 'Orgo',
            'role' => 'driver',
            'default_commission_rate' => 0.0,
            'default_trip_fee' => 1000,
            'status' => 'active',
        ]);

        $class = Classification::create(['name' => 'Fruit']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Rambutan',
            'price' => 500,
            'cost_price' => 200,
            'stock_quantity' => 50,
        ]);
        $customer = Customer::create(['first_name' => 'Elena', 'last_name' => 'Cruz', 'lead_status' => 'converted']);

        // Nov delivered pick-up order with 2 staff: gross 2000, cost 800, profit 1200
        $oNov = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $seller->id,
            'secondary_personnel_id' => $attendant->id,
            'ordered_at' => '2026-11-15',
            'delivered_at' => '2026-11-15',
            'status' => 'delivered',
            'price_type' => 'retail',
            'commission_rate' => 0.10,
            'commission_amount' => 120,
            'secondary_commission_rate' => 0.05,
            'secondary_commission_amount' => 60,
        ]);
        $oNov->items()->create(['plant_id' => $plant->id, 'quantity' => 4, 'unit_price' => 500, 'cost_price' => 200]);

        // Dec delivered order for seller: gross 1000, cost 400, profit 600
        $oDec = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $seller->id,
            'ordered_at' => '2026-12-05',
            'delivered_at' => '2026-12-05',
            'status' => 'delivered',
            'price_type' => 'retail',
            'commission_rate' => 0.10,
            'commission_amount' => 60,
        ]);
        $oDec->items()->create(['plant_id' => $plant->id, 'quantity' => 2, 'unit_price' => 500, 'cost_price' => 200]);

        // Dec pending order for seller: earns 0 until delivered, projected 60
        $oPending = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $seller->id,
            'ordered_at' => '2026-12-10',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
            'commission_rate' => 0.10,
            'commission_amount' => 0,
        ]);
        $oPending->items()->create(['plant_id' => $plant->id, 'quantity' => 2, 'unit_price' => 500, 'cost_price' => 200]);

        // Driver trips: 1 completed, 1 scheduled
        \App\Models\Delivery::create([
            'delivery_date' => '2026-12-05',
            'area' => 'Naga',
            'personnel_id' => $driver->id,
            'driver_fee' => 1000,
            'other_expenses' => 150,
            'status' => 'completed',
        ]);
        \App\Models\Delivery::create([
            'delivery_date' => '2026-12-12',
            'area' => 'Legazpi',
            'personnel_id' => $driver->id,
            'driver_fee' => 1000,
            'other_expenses' => 0,
            'status' => 'scheduled',
        ]);

        // Full all-time profile for primary seller
        $this->actingAs($user)
            ->get("/personnel/{$seller->id}")
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Personnel/Show')
                ->where('person.full_name', 'Blanidel Tuazon')
                ->where('summary.orders_count', 2)
                ->where('summary.pending_orders_count', 1)
                ->where('summary.eligible_profit', 1800)
                ->where('summary.commission_total', 180)
                ->where('summary.projected_commission_total', 60)
                ->where('summary.total_earnings', 180)
                ->where('lifetime.total_earnings', 180)
                ->has('monthlyBreakdown', 2)
                ->where('monthlyBreakdown.0.month', '2026-12')
                ->where('monthlyBreakdown.0.commission_total', 60)
                ->where('monthlyBreakdown.1.month', '2026-11')
                ->where('monthlyBreakdown.1.commission_total', 120)
                ->has('commissionHistory', 3)
                ->where('commissionHistory.0.order_id', $oPending->id)
                ->where('commissionHistory.0.is_realized', false)
                ->where('commissionHistory.0.is_pending', true)
                ->where('commissionHistory.0.commission_amount', 0)
                ->where('commissionHistory.0.projected_commission', 60)
                ->where('commissionHistory.2.order_id', $oNov->id)
                ->where('commissionHistory.2.assignment_role', 'primary')
                ->where('commissionHistory.2.co_staff_name', 'CJ Tuazon')
            );

        // Date-filtered profile keeps lifetime totals intact while narrowing period summary
        $this->actingAs($user)
            ->get("/personnel/{$seller->id}?date_from=2026-12-01&date_to=2026-12-31")
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.orders_count', 1)
                ->where('summary.commission_total', 60)
                ->where('summary.total_earnings', 60)
                ->where('lifetime.orders_count', 2)
                ->where('lifetime.commission_total', 180)
                ->where('lifetime.total_earnings', 180)
                ->has('commissionHistory', 2)
            );

        // Secondary pick-up staff sees their own commission history & role
        $this->actingAs($user)
            ->get("/personnel/{$attendant->id}")
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.orders_count', 1)
                ->where('summary.commission_total', 60)
                ->where('summary.total_earnings', 60)
                ->has('commissionHistory', 1)
                ->where('commissionHistory.0.assignment_role', 'secondary')
                ->where('commissionHistory.0.co_staff_name', 'Blanidel Tuazon')
                ->where('commissionHistory.0.commission_amount', 60)
            );

        // Driver profile shows completed fees only in totals while listing both trips
        $this->actingAs($user)
            ->get("/personnel/{$driver->id}")
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.trips_count', 1)
                ->where('summary.driver_fee_total', 1000)
                ->where('summary.total_earnings', 1000)
                ->has('tripHistory', 2)
            );

        // CSV export contains realized commissions in the active date filter only
        $csvResponse = $this->actingAs($user)
            ->get("/personnel/{$seller->id}/export/csv?date_from=2026-12-01&date_to=2026-12-31");

        $csvResponse->assertStatus(200);
        $this->assertStringContainsString('text/csv', (string) $csvResponse->headers->get('Content-Type'));
        $csvContent = (string) $csvResponse->getContent();
        $this->assertStringContainsString('Blanidel Tuazon', $csvContent);
        $this->assertStringContainsString("#{$oDec->id}", $csvContent);
        $this->assertStringNotContainsString("#{$oNov->id}", $csvContent);
        $this->assertStringNotContainsString("#{$oPending->id}", $csvContent);
    }

    public function test_income_breakdown_completion_date_grouping_math_items_and_payout_tracking(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);

        $seller = Personnel::create([
            'first_name' => 'Blanidel',
            'last_name' => 'Tuazon',
            'role' => 'sales_handler',
            'default_commission_rate' => 0.10,
            'status' => 'active',
        ]);
        $assistant = Personnel::create([
            'first_name' => 'CJ',
            'last_name' => 'Tuazon',
            'role' => 'family_helper',
            'default_commission_rate' => 0.05,
            'status' => 'active',
        ]);
        $driver = Personnel::create([
            'first_name' => 'Kuya',
            'last_name' => 'Orgo',
            'role' => 'driver',
            'default_commission_rate' => 0.0,
            'default_trip_fee' => 1000,
            'status' => 'active',
        ]);

        $class = Classification::create(['name' => 'Fruit']);
        $mango = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Mango',
            'price' => 300,
            'cost_price' => 100,
            'stock_quantity' => 50,
        ]);
        $customer = Customer::create(['first_name' => 'Liza', 'last_name' => 'Reyes', 'lead_status' => 'converted']);

        // Order 1: ordered 2026-11-29, delivered 2026-12-02 -> MUST group into 2026-12!
        // Gross = 4*300 = 1200, disc = 100, ship = 50 -> net = 1150, cost = 400 -> profit = 750
        // Primary (10%) = 75, Secondary (5%) = 37.50
        $oCrossMonth = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $seller->id,
            'secondary_personnel_id' => $assistant->id,
            'ordered_at' => '2026-11-29',
            'delivered_at' => '2026-12-02',
            'status' => 'delivered',
            'price_type' => 'retail',
            'order_discount' => 100,
            'shipping_fee' => 50,
            'commission_rate' => 0.10,
            'commission_amount' => 75,
            'secondary_commission_rate' => 0.05,
            'secondary_commission_amount' => 37.50,
        ]);
        $oCrossMonth->items()->create([
            'plant_id' => $mango->id,
            'quantity' => 4,
            'unit_price' => 300,
            'cost_price' => 100,
        ]);

        // Order 2: older delivered order with delivered_at = null -> falls back to ordered_at (2026-11-10)
        // Gross = 2*300 = 600, cost = 200 -> profit = 400 -> Primary (10%) = 40
        $oLegacy = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $seller->id,
            'ordered_at' => '2026-11-10',
            'delivered_at' => null,
            'status' => 'delivered',
            'price_type' => 'retail',
            'commission_rate' => 0.10,
            'commission_amount' => 40,
        ]);
        $oLegacy->items()->create([
            'plant_id' => $mango->id,
            'quantity' => 2,
            'unit_price' => 300,
            'cost_price' => 100,
        ]);

        // Completed driver trip on 2026-12-02 -> 1000
        \App\Models\Delivery::create([
            'delivery_date' => '2026-12-02',
            'area' => 'Albay',
            'personnel_id' => $driver->id,
            'driver_fee' => 1000,
            'other_expenses' => 0,
            'status' => 'completed',
        ]);

        // 1. Income Breakdown filtered to December includes cross-month order + driver trip, excludes Nov fallback order
        $this->actingAs($user)
            ->get('/personnel?tab=breakdown&date_from=2026-12-01&date_to=2026-12-31')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Personnel/Index')
                ->where('activeTab', 'breakdown')
                ->where('incomeBreakdown.summary.primary_commission', 75)
                ->where('incomeBreakdown.summary.secondary_commission', 37.5)
                ->where('incomeBreakdown.summary.driver_fee', 1000)
                ->where('incomeBreakdown.summary.total_earnings', 1112.5)
                // All-time unpaid balance still includes Nov fallback order (40) -> 1152.5 total!
                ->where('incomeBreakdown.summary.unpaid_balance', 1152.5)
                ->has('incomeBreakdown.trends.monthly', 1)
                ->where('incomeBreakdown.trends.monthly.0.month', '2026-12')
                ->where('incomeBreakdown.trends.monthly.0.primary_commission', 75)
                ->where('incomeBreakdown.trends.monthly.0.secondary_commission', 37.5)
                ->where('incomeBreakdown.trends.monthly.0.driver_fee', 1000)
                ->has('incomeBreakdown.order_entries', 2)
                ->where('incomeBreakdown.order_entries.0.earned_date', '2026-12-02')
                ->where('incomeBreakdown.order_entries.0.math_items.0.plant_name', 'Mango')
                ->where('incomeBreakdown.order_entries.0.math_items.0.line_sales', 1200)
                ->where('incomeBreakdown.order_entries.0.math_items.0.line_cost', 400)
                ->where('incomeBreakdown.order_entries.0.math_items.0.line_profit', 800)
            );

        // 2. Capture Dashboard & Reports net_profit before payout (must remain identical after payout)
        $dashBefore = $this->actingAs($user)->get('/')->viewData('page')['props']['analytics']['kpis']['net_profit'];
        $repBefore = $this->actingAs($user)->get('/reports')->viewData('page')['props']['summary']['net_profit'];

        // 3. Reject overpayment beyond seller's all-time unpaid balance (75 + 40 = 115)
        $this->actingAs($user)
            ->post('/personnel/payouts', [
                'personnel_id' => $seller->id,
                'payout_date' => '2026-12-25',
                'amount' => 116,
                'notes' => 'Too high',
            ])
            ->assertSessionHasErrors('amount');
        $this->assertDatabaseCount('personnel_payouts', 0);

        // 4. Record partial payout of 50 for seller -> unpaid balance drops to 65
        $this->actingAs($user)
            ->post('/personnel/payouts', [
                'personnel_id' => $seller->id,
                'payout_date' => '2026-12-25',
                'amount' => 50,
                'notes' => 'Cash advance settled',
            ])
            ->assertSessionHas('success');

        $payout = \App\Models\PersonnelPayout::firstOrFail();
        $this->assertDatabaseCount('expenses', 0);

        // Dashboard and Reports net_profit are completely unaffected by recording payouts
        $dashAfter = $this->actingAs($user)->get('/')->viewData('page')['props']['analytics']['kpis']['net_profit'];
        $repAfter = $this->actingAs($user)->get('/reports')->viewData('page')['props']['summary']['net_profit'];
        $this->assertEquals($dashBefore, $dashAfter);
        $this->assertEquals($repBefore, $repAfter);

        // 5. Verify date-filtered profile still shows true all-time unpaid balance (65)
        $this->actingAs($user)
            ->get("/personnel/{$seller->id}?date_from=2026-12-01&date_to=2026-12-31")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.total_earnings', 75)
                ->where('summary.period_paid', 50)
                ->where('lifetime.total_earnings', 115)
                ->where('lifetime.total_paid', 50)
                ->where('lifetime.unpaid_balance', 65)
                ->has('payouts', 1)
                ->has('incomeTrends.daily', 1)
                ->where('incomeTrends.daily.0.date', '2026-12-02')
                ->where('incomeTrends.daily.0.primary_commission', 75)
            );

        // 6. Reject editing payout to exceed true available balance (115), then allow editing to 115 (full pay)
        $this->actingAs($user)
            ->put("/personnel/payouts/{$payout->id}", [
                'personnel_id' => $seller->id,
                'payout_date' => '2026-12-25',
                'amount' => 120,
                'notes' => 'Still too high',
            ])
            ->assertSessionHasErrors('amount');

        $this->actingAs($user)
            ->put("/personnel/payouts/{$payout->id}", [
                'personnel_id' => $seller->id,
                'payout_date' => '2026-12-25',
                'amount' => 115,
                'notes' => 'Full settlement',
            ])
            ->assertSessionHas('success');

        $this->actingAs($user)
            ->get("/personnel/{$seller->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('lifetime.total_paid', 115)
                ->where('lifetime.unpaid_balance', 0)
            );

        // 7. Delete payout restores full unpaid balance (115)
        $this->actingAs($user)
            ->delete("/personnel/payouts/{$payout->id}")
            ->assertSessionHas('success');

        $this->actingAs($user)
            ->get("/personnel/{$seller->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('lifetime.total_paid', 0)
                ->where('lifetime.unpaid_balance', 115)
                ->has('payouts', 0)
            );
    }
}

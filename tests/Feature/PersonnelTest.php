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
}

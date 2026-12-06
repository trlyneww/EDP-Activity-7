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

    public function test_personnel_crud_and_listing(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);

        $this->actingAs($user)
            ->post('/personnel', [
                'first_name' => 'Marco',
                'last_name' => 'Diaz',
                'contact_no' => '09182223333',
                'email' => 'marco@example.com',
                'status' => 'active',
            ])
            ->assertSessionHas('success');

        $person = Personnel::where('first_name', 'Marco')->firstOrFail();

        $this->actingAs($user)->get('/personnel')->assertStatus(200);

        $this->actingAs($user)
            ->put("/personnel/{$person->id}", [
                'first_name' => 'Marco',
                'last_name' => 'Diaz',
                'status' => 'inactive',
            ])
            ->assertSessionHas('success');

        $this->assertSame('inactive', $person->fresh()->status);

        $this->actingAs($user)
            ->delete("/personnel/{$person->id}")
            ->assertSessionHas('success');
        $this->assertDatabaseCount('personnel', 0);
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

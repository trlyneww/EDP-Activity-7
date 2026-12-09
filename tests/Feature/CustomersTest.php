<?php

namespace Tests\Feature;

use App\Models\Classification;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Plant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CustomersTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_crud_history_and_csv_export(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);

        $this->actingAs($user)
            ->post('/customers', [
                'first_name' => 'Elena',
                'last_name' => 'Santos',
                'fb_name' => 'Elena S. Bicol',
                'contact_no' => '09170001111',
                'address' => 'Quezon City',
                'landmark' => 'Near Circle',
                'lead_status' => 'new',
            ])
            ->assertSessionHas('success');

        $customer = Customer::where('first_name', 'Elena')->firstOrFail();
        $this->assertSame('Elena S. Bicol', $customer->fb_name);
        $this->assertSame('Near Circle', $customer->landmark);

        $this->actingAs($user)
            ->get('/customers?search=Bicol')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('customers.data.0.id', $customer->id)
                ->where('customers.data.0.fb_name', 'Elena S. Bicol')
                ->where('customers.data.0.landmark', 'Near Circle')
            );

        $this->actingAs($user)
            ->get('/customers?search=Circle')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('customers.data.0.id', $customer->id)
            );

        $this->actingAs($user)
            ->getJson("/customers/{$customer->id}")
            ->assertStatus(200)
            ->assertJsonPath('customer.id', $customer->id)
            ->assertJsonPath('customer.fb_name', 'Elena S. Bicol')
            ->assertJsonPath('customer.landmark', 'Near Circle');

        $csvResponse = $this->actingAs($user)
            ->get('/customers/export/csv')
            ->assertStatus(200)
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $csvContent = $csvResponse->getContent();
        $this->assertStringContainsString('FB Name', $csvContent);
        $this->assertStringContainsString('Landmark', $csvContent);
        $this->assertStringContainsString('Elena S. Bicol', $csvContent);
        $this->assertStringContainsString('Near Circle', $csvContent);

        $this->assertDatabaseHas('export_history', [
            'report_type' => 'Customer Report',
            'exported_by_user_id' => $user->id,
        ]);
    }

    public function test_customers_support_column_sorting(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
        $class = Classification::create(['name' => 'Trees']);
        $plant = Plant::create(['classification_id' => $class->id, 'name' => 'Narra', 'price' => 100, 'stock_quantity' => 50]);

        $zoe = Customer::create(['first_name' => 'Zoe', 'last_name' => 'Cruz', 'lead_status' => 'no_reply']);
        $ben = Customer::create(['first_name' => 'Ben', 'last_name' => 'Alba', 'lead_status' => 'converted']);

        $order = Order::create([
            'customer_id' => $zoe->id,
            'ordered_at' => '2026-12-03',
            'status' => 'delivered',
            'price_type' => 'retail',
        ]);
        $order->items()->create(['plant_id' => $plant->id, 'quantity' => 4, 'unit_price' => 100]);

        $this->actingAs($user)
            ->get('/customers?sort=name&dir=asc')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customers/Index')
                ->where('filters.sort', 'name')
                ->where('filters.dir', 'asc')
                ->where('customers.data.0.first_name', 'Ben')
                ->where('customers.data.1.first_name', 'Zoe')
            );

        $this->actingAs($user)
            ->get('/customers?sort=total_spent&dir=desc')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('customers.data.0.first_name', 'Zoe')
                ->where('customers.data.1.first_name', 'Ben')
            );

        $this->actingAs($user)
            ->get('/customers?sort=lead_status&dir=asc')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('customers.data.0.lead_status', 'converted')
            );
    }

    public function test_can_update_customer_lead_status_via_patch(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
        $customer = Customer::create(['first_name' => 'Maya', 'last_name' => 'Sol', 'lead_status' => 'new']);

        $this->actingAs($user)
            ->patch("/customers/{$customer->id}/status", ['lead_status' => 'converted'])
            ->assertSessionHas('success');

        $this->assertSame('converted', $customer->fresh()->lead_status);

        $this->actingAs($user)
            ->patch("/customers/{$customer->id}/status", ['lead_status' => 'invalid_status'])
            ->assertSessionHasErrors('lead_status');

        $this->assertSame('converted', $customer->fresh()->lead_status);
    }
}

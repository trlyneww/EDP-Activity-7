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

        $createResponse = $this->actingAs($user)
            ->post('/customers', [
                'first_name' => 'Elena',
                'last_name' => 'Santos',
                'fb_name' => 'Elena S. Bicol',
                'contact_no' => '09170001111',
                'address' => 'Quezon City',
                'landmark' => 'Near Circle',
            ])
            ->assertSessionHas('success');

        $customer = Customer::where('first_name', 'Elena')->firstOrFail();
        $createResponse->assertSessionHas('created_customer', [
            'id' => $customer->id,
            'name' => 'Elena S. Bicol',
        ]);
        $this->assertSame('converted', $customer->lead_status);
        $this->assertSame('Elena S. Bicol', $customer->fb_name);
        $this->assertSame('Near Circle', $customer->landmark);

        $this->actingAs($user)
            ->get('/customers?search=Bicol')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('totalCustomers', 1)
                ->missing('leadCounts')
                ->where('customers.data.0.id', $customer->id)
                ->where('customers.data.0.fb_name', 'Elena S. Bicol')
                ->where('customers.data.0.landmark', 'Near Circle')
                ->missing('customers.data.0.lead_status')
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
            ->assertJsonPath('customer.landmark', 'Near Circle')
            ->assertJsonMissingPath('customer.lead_status');

        $csvResponse = $this->actingAs($user)
            ->get('/customers/export/csv')
            ->assertStatus(200)
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $csvContent = $csvResponse->getContent();
        $this->assertStringContainsString('FB Name', $csvContent);
        $this->assertStringContainsString('Landmark', $csvContent);
        $this->assertStringNotContainsString('Lead Status', $csvContent);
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
                ->where('filters.sort', 'id')
            );
    }

    public function test_lead_status_route_is_removed_and_legacy_records_remain_accessible(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
        $legacyNew = Customer::create(['first_name' => 'Maya', 'last_name' => 'Sol', 'lead_status' => 'new']);
        $legacyNoReply = Customer::create(['first_name' => 'Rico', 'last_name' => 'Tan', 'lead_status' => 'no_reply']);

        $this->actingAs($user)
            ->patch("/customers/{$legacyNew->id}/status", ['lead_status' => 'converted'])
            ->assertNotFound();

        $this->actingAs($user)
            ->get('/customers')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('totalCustomers', 2)
                ->has('customers.data', 2)
                ->missing('customers.data.0.lead_status')
                ->missing('customers.data.1.lead_status')
            );

        $this->actingAs($user)
            ->put("/customers/{$legacyNoReply->id}", [
                'first_name' => 'Rico',
                'last_name' => 'Tan',
                'fb_name' => 'Rico Plantito',
                'contact_no' => '09171239999',
                'address' => 'Albay, Legazpi',
                'landmark' => '',
            ])
            ->assertSessionHas('success');

        $this->assertSame('Rico Plantito', $legacyNoReply->fresh()->fb_name);
    }

    public function test_blank_optional_customer_fields_default_to_na_on_store_and_update(): void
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
                'first_name' => 'Joybel',
                'last_name' => '',
                'fb_name' => '',
                'contact_no' => '',
                'address' => '',
                'landmark' => '',
            ])
            ->assertSessionHas('success');

        $customer = Customer::where('first_name', 'Joybel')->firstOrFail();
        $this->assertSame('converted', $customer->lead_status);
        $this->assertSame('', $customer->last_name);
        $this->assertSame('N/A', $customer->fb_name);
        $this->assertSame('N/A', $customer->contact_no);
        $this->assertSame('N/A', $customer->address);
        $this->assertSame('N/A', $customer->landmark);

        $this->actingAs($user)
            ->put("/customers/{$customer->id}", [
                'first_name' => 'Joybel',
                'last_name' => 'Bugna',
                'fb_name' => 'Joybel FB',
                'contact_no' => '',
                'address' => 'Sorsogon, Gubat',
                'landmark' => '',
            ])
            ->assertSessionHas('success');

        $customer->refresh();
        $this->assertSame('Bugna', $customer->last_name);
        $this->assertSame('Joybel FB', $customer->fb_name);
        $this->assertSame('Joybel FB', $customer->displayName());
        $this->assertSame('Joybel Bugna', $customer->secondaryName());
        $this->assertSame('N/A', $customer->contact_no);
        $this->assertSame('Sorsogon, Gubat', $customer->address);
        $this->assertSame('N/A', $customer->landmark);

        // Creating a customer with ONLY FB Name and empty first_name + last_name is allowed and defaults to converted
        $this->actingAs($user)
            ->post('/customers', [
                'fb_name' => 'Plantita Bicol',
                'first_name' => '',
                'last_name' => '',
                'contact_no' => '',
                'address' => '',
                'landmark' => '',
            ])
            ->assertSessionHas('success');

        $fbOnly = Customer::where('fb_name', 'Plantita Bicol')->firstOrFail();
        $this->assertSame('converted', $fbOnly->lead_status);
        $this->assertSame('', $fbOnly->first_name);
        $this->assertSame('', $fbOnly->last_name);
        $this->assertSame('Plantita Bicol', $fbOnly->displayName());
        $this->assertNull($fbOnly->secondaryName());

        $this->actingAs($user)
            ->get('/customers')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('customers.data.0.id', $fbOnly->id)
                ->where('customers.data.0.full_name', 'Plantita Bicol')
                ->where('customers.data.0.secondary_name', null)
            );
    }
}

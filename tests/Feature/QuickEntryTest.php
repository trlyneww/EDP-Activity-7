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

class QuickEntryTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdmin(): User
    {
        return User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
    }

    public function test_quick_entry_page_renders_with_catalog_customers_and_address_suggestions(): void
    {
        $user = $this->makeAdmin();
        $cat = Classification::create(['name' => 'Grafted']);
        Plant::create(['classification_id' => $cat->id, 'name' => 'Guimaras Mango', 'price' => 250, 'cost_price' => 100, 'stock_quantity' => 5]);
        Customer::create(['first_name' => 'Ana', 'last_name' => 'Cruz', 'address' => 'Albay, Daraga', 'lead_status' => 'new']);

        $this->actingAs($user)
            ->get('/orders/quick-entry')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/QuickEntry')
                ->has('customers', 1)
                ->has('plants', 1)
                ->has('addressSuggestions')
            );
    }

    public function test_quick_entry_creates_customer_and_order_together_and_supports_customer_only_lead_and_returning_customer(): void
    {
        $user = $this->makeAdmin();
        $cat = Classification::create(['name' => 'Grafted']);
        $mango = Plant::create(['classification_id' => $cat->id, 'name' => 'Guimaras Mango', 'price' => 250, 'cost_price' => 100, 'stock_quantity' => 5]);
        $staff = Personnel::create(['first_name' => 'Blanidel', 'last_name' => 'Tuazon', 'role' => 'sales_handler', 'default_commission_rate' => 0.10, 'status' => 'active']);

        // 1. New customer + order in one request (auto-splits full name & persists fb_name + landmark)
        $res1 = $this->actingAs($user)->postJson('/orders/quick-entry', [
            'full_name' => 'Maria Clara Santos',
            'fb_name' => 'Maria CS',
            'contact_no' => '09171234567',
            'address' => 'Albay, Legazpi',
            'landmark' => 'Near SM Legazpi',
            'ordered_at' => '2026-12-08',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
            'personnel_id' => $staff->id,
            'items' => [
                ['plant_id' => $mango->id, 'quantity' => 2, 'unit_price' => 250, 'item_discount' => 0],
            ],
        ]);

        $res1->assertStatus(201)
            ->assertJsonPath('mode', 'order')
            ->assertJsonPath('customer_created', true)
            ->assertJsonPath('customer.first_name', 'Maria Clara')
            ->assertJsonPath('customer.last_name', 'Santos')
            ->assertJsonPath('customer.fb_name', 'Maria CS')
            ->assertJsonPath('customer.landmark', 'Near SM Legazpi')
            ->assertJsonPath('customer.lead_status', 'converted')
            ->assertJsonPath('order.customer_fb_name', 'Maria CS')
            ->assertJsonPath('order.customer_landmark', 'Near SM Legazpi')
            ->assertJsonPath('order.net_total', 500)
            ->assertJsonPath('order.status', 'waiting_delivery');

        // 2. Customer-only Quick Entry when items is empty records customer as converted
        $res2 = $this->actingAs($user)->postJson('/orders/quick-entry', [
            'full_name' => 'Pedro Reyes',
            'contact_no' => '09181112222',
            'address' => 'Camarines Sur, Naga',
            'items' => [],
        ]);

        $res2->assertStatus(201)
            ->assertJsonPath('mode', 'customer_only')
            ->assertJsonPath('customer_created', true)
            ->assertJsonPath('customer.lead_status', 'converted')
            ->assertJsonPath('order', null);

        $this->assertSame(1, Order::count());
        $pedroId = $res2->json('customer.id');

        // 3. Returning legacy 'new' customer + order promotes 'new' -> 'converted' without duplicating customer & saves fb_name/landmark
        Customer::whereKey($pedroId)->update(['lead_status' => 'new']);
        $res3 = $this->actingAs($user)->postJson('/orders/quick-entry', [
            'customer_id' => $pedroId,
            'fb_name' => 'Pedro Plantito',
            'landmark' => 'Tapat ng 7-Eleven',
            'update_existing_customer' => true,
            'ordered_at' => 'N/A',
            'status' => 'will_order',
            'price_type' => 'retail',
            'personnel_id' => $staff->id,
            'items' => [
                ['plant_id' => $mango->id, 'quantity' => 1, 'unit_price' => 250],
            ],
        ]);

        $res3->assertStatus(201)
            ->assertJsonPath('mode', 'order')
            ->assertJsonPath('customer_created', false)
            ->assertJsonPath('customer.id', $pedroId)
            ->assertJsonPath('customer.fb_name', 'Pedro Plantito')
            ->assertJsonPath('customer.landmark', 'Tapat ng 7-Eleven')
            ->assertJsonPath('customer.lead_status', 'converted')
            ->assertJsonPath('order.ordered_at', 'N/A');

        $this->actingAs($user)
            ->get('/orders?search=Maria%20CS')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.data.0.customer_fb_name', 'Maria CS')
                ->where('orders.data.0.customer_landmark', 'Near SM Legazpi')
            );

        $this->actingAs($user)
            ->get('/orders?tab=deliveries')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('deliveryCandidates.0.customer_fb_name', 'Pedro Plantito')
                ->where('deliveryCandidates.0.customer_landmark', 'Tapat ng 7-Eleven')
            );

        $this->assertSame(2, Customer::count());
        $this->assertSame(2, Order::count());

        // 4. Validation requires customer_id, full_name, or fb_name
        $this->actingAs($user)
            ->postJson('/orders/quick-entry', ['items' => []])
            ->assertStatus(422)
            ->assertJsonValidationErrors('full_name');

        // 5. Empty optional customer fields in Quick Entry default to 'N/A' and upgrade cleanly when real values are provided later
        $naRes = $this->actingAs($user)->postJson('/orders/quick-entry', [
            'full_name' => 'Karla Vega',
            'fb_name' => '',
            'contact_no' => '',
            'address' => '',
            'landmark' => '',
            'items' => [],
        ]);

        $naRes->assertStatus(201)
            ->assertJsonPath('customer.fb_name', 'N/A')
            ->assertJsonPath('customer.contact_no', 'N/A')
            ->assertJsonPath('customer.address', 'N/A')
            ->assertJsonPath('customer.landmark', 'N/A')
            ->assertJsonPath('customer.lead_status', 'converted');

        $karlaId = $naRes->json('customer.id');

        $this->actingAs($user)->postJson('/orders/quick-entry', [
            'customer_id' => $karlaId,
            'address' => 'Sorsogon, Gubat, Naagtan',
            'contact_no' => '09195556666',
            'items' => [],
        ])->assertStatus(201)
            ->assertJsonPath('customer.address', 'Sorsogon, Gubat, Naagtan')
            ->assertJsonPath('customer.contact_no', '09195556666')
            ->assertJsonPath('customer.fb_name', 'N/A');

        // 6. Quick Entry with ONLY fb_name (empty first/last name) uses fb_name as primary full_name and defaults to converted
        $this->actingAs($user)->postJson('/orders/quick-entry', [
            'fb_name' => 'Gubat Gardener',
            'full_name' => '',
            'items' => [],
        ])->assertStatus(201)
            ->assertJsonPath('customer.fb_name', 'Gubat Gardener')
            ->assertJsonPath('customer.first_name', '')
            ->assertJsonPath('customer.last_name', '')
            ->assertJsonPath('customer.full_name', 'Gubat Gardener')
            ->assertJsonPath('customer.lead_status', 'converted');
    }
}

<?php

namespace Tests\Feature;

use App\Models\Classification;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Personnel;
use App\Models\Plant;
use App\Models\Supplier;
use App\Models\SupplierCatalogItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DuplicatePreventionTest extends TestCase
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

    public function test_customers_duplicate_warning_with_phone_normalization_and_override(): void
    {
        $user = $this->createUser();
        $existing = Customer::create([
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'fb_name' => 'Maria S. Official',
            'contact_no' => '0917-123-4567',
            'address' => 'Albay, Legazpi',
            'lead_status' => 'converted',
        ]);

        // Pre-check matches normalized +63 phone number
        $this->actingAs($user)
            ->postJson('/customers/check-duplicates', [
                'fb_name' => 'Different Person',
                'contact_no' => '+63 917 123 4567',
            ])
            ->assertOk()
            ->assertJsonCount(1, 'matches')
            ->assertJsonPath('matches.0.id', $existing->id)
            ->assertJsonPath('matches.0.reasons.0', 'Same phone number');

        // Pre-check matches case-insensitive FB name and full name, ignores N/A and self
        $this->actingAs($user)
            ->postJson('/customers/check-duplicates', [
                'fb_name' => '  maria s. official ',
                'contact_no' => 'N/A',
            ])
            ->assertOk()
            ->assertJsonCount(1, 'matches');

        $this->actingAs($user)
            ->postJson('/customers/check-duplicates', [
                'fb_name' => 'Maria S. Official',
                'contact_no' => '09171234567',
                'ignore_id' => $existing->id,
            ])
            ->assertOk()
            ->assertJsonCount(0, 'matches');

        // Creating duplicate without confirm_duplicate returns validation warning
        $this->actingAs($user)
            ->post('/customers', [
                'fb_name' => 'Pedro Santos',
                'first_name' => 'Pedro',
                'last_name' => 'Santos',
                'contact_no' => '+63 917 123 4567',
            ])
            ->assertSessionHasErrors('duplicate_customer');
        $this->assertSame(1, Customer::count());

        // Creating with confirm_duplicate = true succeeds (e.g. family member sharing phone)
        $this->actingAs($user)
            ->post('/customers', [
                'fb_name' => 'Pedro Santos',
                'first_name' => 'Pedro',
                'last_name' => 'Santos',
                'contact_no' => '+63 917 123 4567',
                'confirm_duplicate' => true,
            ])
            ->assertSessionHas('success');
        $this->assertSame(2, Customer::count());

        // Updating own record without changing to match another customer still warns only if another matches
        $this->actingAs($user)
            ->put("/customers/{$existing->id}", [
                'fb_name' => 'Maria S. Official',
                'first_name' => 'Maria',
                'last_name' => 'Santos',
                'contact_no' => '0918-999-8888',
            ])
            ->assertSessionHas('success');
    }

    public function test_quick_entry_and_orders_detect_duplicate_customers_and_rapid_duplicate_orders(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Fruit']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Calamansi',
            'price' => 150,
            'cost_price' => 60,
            'stock_quantity' => 20,
        ]);
        $handler = Personnel::create([
            'first_name' => 'Blanidel',
            'last_name' => 'Tuazon',
            'role' => 'sales_handler',
            'default_commission_rate' => 0.10,
            'status' => 'active',
        ]);
        $customer = Customer::create([
            'first_name' => 'Elena',
            'last_name' => 'Cruz',
            'fb_name' => 'Elena Cruz',
            'contact_no' => '09195556666',
            'address' => 'Albay, Daraga',
            'lead_status' => 'converted',
        ]);

        // Quick Entry warns (409) when creating a new customer with a matching name/phone
        $this->actingAs($user)
            ->postJson('/orders/quick-entry', [
                'fb_name' => 'elena cruz',
                'contact_no' => 'N/A',
                'status' => 'waiting_delivery',
                'personnel_id' => $handler->id,
                'items' => [['plant_id' => $plant->id, 'quantity' => 2]],
            ])
            ->assertStatus(409)
            ->assertJsonPath('duplicate_type', 'customer')
            ->assertJsonPath('matches.0.id', $customer->id);

        // Quick Entry succeeds with confirm_duplicate = true
        $this->actingAs($user)
            ->postJson('/orders/quick-entry', [
                'fb_name' => 'Elena Cruz Jr',
                'contact_no' => '+63 919 555 6666',
                'confirm_duplicate' => true,
                'status' => 'waiting_delivery',
                'personnel_id' => $handler->id,
                'items' => [['plant_id' => $plant->id, 'quantity' => 2]],
            ])
            ->assertStatus(201);

        // Save an order for $customer via Quick Entry
        $this->actingAs($user)
            ->postJson('/orders/quick-entry', [
                'customer_id' => $customer->id,
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'personnel_id' => $handler->id,
                'items' => [['plant_id' => $plant->id, 'quantity' => 3]],
            ])
            ->assertStatus(201);

        // Accidental double-submit of identical order via Quick Entry returns 409
        $this->actingAs($user)
            ->postJson('/orders/quick-entry', [
                'customer_id' => $customer->id,
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'personnel_id' => $handler->id,
                'items' => [['plant_id' => $plant->id, 'quantity' => 3]],
            ])
            ->assertStatus(409)
            ->assertJsonPath('duplicate_type', 'order');

        // Confirming duplicate order succeeds
        $this->actingAs($user)
            ->postJson('/orders/quick-entry', [
                'customer_id' => $customer->id,
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'personnel_id' => $handler->id,
                'confirm_duplicate_order' => true,
                'items' => [['plant_id' => $plant->id, 'quantity' => 3]],
            ])
            ->assertStatus(201);

        // Standard Add Order check-duplicates endpoint and store guard
        $this->actingAs($user)
            ->postJson('/orders/check-duplicates', [
                'customer_id' => $customer->id,
                'price_type' => 'retail',
                'order_discount' => 0,
                'items' => [['plant_id' => $plant->id, 'quantity' => 3]],
            ])
            ->assertOk()
            ->assertJsonPath('matches.0.items_summary', '3× Calamansi');

        $countBefore = Order::count();
        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'personnel_id' => $handler->id,
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'items' => [['plant_id' => $plant->id, 'quantity' => 3]],
            ])
            ->assertSessionHasErrors('duplicate_order');
        $this->assertSame($countBefore, Order::count());

        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'personnel_id' => $handler->id,
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'confirm_duplicate_order' => true,
                'items' => [['plant_id' => $plant->id, 'quantity' => 3]],
            ])
            ->assertSessionHas('success');
        $this->assertSame($countBefore + 1, Order::count());
    }

    public function test_case_insensitive_hard_blocks_across_plants_classifications_suppliers_personnel_and_expense_categories(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Fruit Trees']);

        // 1. Classifications: case-insensitive block
        $this->actingAs($user)
            ->post('/inventory/classifications', ['name' => '  fruit   trees '])
            ->assertSessionHasErrors('name');

        // 2. Plants: case-insensitive block on create and rename, allowed on self-update
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Avocado Cardinal',
            'price' => 200,
            'stock_quantity' => 5,
        ]);
        $otherPlant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Guimaras Mango',
            'price' => 250,
            'stock_quantity' => 5,
        ]);

        $this->actingAs($user)
            ->post('/inventory', [
                'classification_id' => $class->id,
                'name' => '  avocado  cardinal ',
                'price' => 220,
                'stock_quantity' => 0,
            ])
            ->assertSessionHasErrors('name');

        // Updating self keeps its own name cleanly
        $this->actingAs($user)
            ->put("/inventory/{$plant->id}", [
                'classification_id' => $class->id,
                'name' => 'Avocado Cardinal',
                'price' => 210,
                'stock_quantity' => 5,
            ])
            ->assertSessionHas('success');

        // Renaming to another existing plant (case-insensitive) is blocked
        $this->actingAs($user)
            ->put("/inventory/{$otherPlant->id}", [
                'classification_id' => $class->id,
                'name' => 'AVOCADO CARDINAL',
                'price' => 250,
                'stock_quantity' => 5,
            ])
            ->assertSessionHasErrors('name');

        // 3. Suppliers: case-insensitive block + case-insensitive catalog item upsert
        $supplier = Supplier::create(['name' => 'Laguna Nursery', 'status' => 'active']);
        $otherSupplier = Supplier::create(['name' => 'Bicol Nursery', 'status' => 'active']);

        $this->actingAs($user)
            ->post('/suppliers', [
                'name' => '  laguna   nursery ',
                'status' => 'active',
            ])
            ->assertSessionHasErrors('name');

        $this->actingAs($user)
            ->put("/suppliers/{$otherSupplier->id}", [
                'name' => 'LAGUNA NURSERY',
                'status' => 'active',
            ])
            ->assertSessionHasErrors('name');

        $this->actingAs($user)
            ->post("/suppliers/{$supplier->id}/catalog-items", [
                'name' => 'Chocanan Mango',
                'size' => 'Medium',
                'unit_price' => 150,
            ])
            ->assertSessionHas('success');

        $this->actingAs($user)
            ->post("/suppliers/{$supplier->id}/catalog-items", [
                'name' => '  chocanan mango ',
                'size' => 'medium',
                'unit_price' => 165,
            ])
            ->assertSessionHas('success');

        $this->assertSame(1, SupplierCatalogItem::where('supplier_id', $supplier->id)->count());
        $this->assertEquals(165.0, (float) SupplierCatalogItem::where('supplier_id', $supplier->id)->first()->unit_price);

        // 4. Personnel: case-insensitive full name, normalized phone, and email checks
        $staff = Personnel::create([
            'first_name' => 'Blanidel',
            'last_name' => 'Tuazon',
            'role' => 'sales_handler',
            'contact_no' => '0917-000-1111',
            'email' => 'Blay@Example.com',
            'status' => 'active',
        ]);

        $this->actingAs($user)
            ->post('/personnel', [
                'first_name' => ' blanidel ',
                'last_name' => 'TUAZON',
                'role' => 'sales_handler',
                'status' => 'active',
            ])
            ->assertSessionHasErrors('first_name');

        $this->actingAs($user)
            ->post('/personnel', [
                'first_name' => 'New',
                'last_name' => 'Staff',
                'role' => 'sales_handler',
                'contact_no' => '+63 917 000 1111',
                'status' => 'active',
            ])
            ->assertSessionHasErrors('contact_no');

        $this->actingAs($user)
            ->post('/personnel', [
                'first_name' => 'Another',
                'last_name' => 'Staff',
                'role' => 'sales_handler',
                'email' => 'blay@example.com',
                'status' => 'active',
            ])
            ->assertSessionHasErrors('email');

        // Updating self works cleanly
        $this->actingAs($user)
            ->put("/personnel/{$staff->id}", [
                'first_name' => 'Blanidel',
                'last_name' => 'Tuazon',
                'role' => 'sales_handler',
                'contact_no' => '0917-000-1111',
                'email' => 'blay@example.com',
                'status' => 'active',
            ])
            ->assertSessionHas('success');

        // 5. Expense categories: case-insensitive trimmed duplicate block
        $this->actingAs($user)
            ->post('/expenses/categories', ['name' => '  fuel / gas '])
            ->assertSessionHasErrors('name');
    }
}

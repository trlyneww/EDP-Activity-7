<?php

namespace Tests\Feature;

use App\Models\Classification;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Plant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class InventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_inventory_crud_restock_previous_cost_and_delete_guard(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);

        $this->actingAs($user)
            ->post('/inventory/classifications', ['name' => 'Herbs'])
            ->assertSessionHas('success');

        $class = Classification::where('name', 'Herbs')->firstOrFail();

        // Adding a plant without stock_quantity defaults strictly to 0 stock and creates no unattributed opening lot
        $this->actingAs($user)
            ->post('/inventory', [
                'classification_id' => $class->id,
                'name' => 'Basil',
                'price' => 120,
                'cost_price' => 50,
            ])
            ->assertSessionHas('success');

        $plant = Plant::where('name', 'Basil')->firstOrFail();
        $this->assertSame(0, $plant->stock_quantity);
        $this->assertNull($plant->last_restocked_at);
        $this->assertSame(0, $plant->stockLots()->count());

        // Even if stock_quantity is sent when creating a plant, the server forces 0 stock so inventory enters strictly via restocks
        $this->actingAs($user)
            ->post('/inventory', [
                'classification_id' => $class->id,
                'name' => 'Rosemary',
                'price' => 150,
                'cost_price' => 70,
                'stock_quantity' => 25,
            ])
            ->assertSessionHas('success');

        $rosemary = Plant::where('name', 'Rosemary')->firstOrFail();
        $this->assertSame(0, $rosemary->stock_quantity);
        $this->assertNull($rosemary->last_restocked_at);
        $this->assertSame(0, $rosemary->stockLots()->count());

        // Editing an existing plant still supports updating pricing and manual stock adjustments
        $this->actingAs($user)
            ->put("/inventory/{$rosemary->id}", [
                'classification_id' => $class->id,
                'name' => 'Rosemary',
                'price' => 160,
                'cost_price' => 70,
                'stock_quantity' => 3,
            ])
            ->assertSessionHas('success');
        $this->assertSame(3, $rosemary->fresh()->stock_quantity);

        $this->actingAs($user)
            ->post("/inventory/{$plant->id}/restock", [
                'quantity' => 5,
                'cost_price' => 60,
            ])
            ->assertSessionHas('success');

        $plant->refresh();
        $this->assertSame(5, $plant->stock_quantity);
        $this->assertEquals(50.0, (float) $plant->previous_cost_price);
        $this->assertEquals(60.0, (float) $plant->cost_price);

        $customer = Customer::create(['first_name' => 'Ana', 'lead_status' => 'new']);
        $order = Order::create([
            'customer_id' => $customer->id,
            'ordered_at' => '2026-12-05',
            'status' => 'will_order',
            'price_type' => 'retail',
        ]);
        OrderItem::create([
            'order_id' => $order->id,
            'plant_id' => $plant->id,
            'quantity' => 1,
            'unit_price' => 120,
        ]);

        $this->actingAs($user)
            ->delete("/inventory/{$plant->id}")
            ->assertSessionHas('error');
        $this->assertDatabaseHas('plants', ['id' => $plant->id]);
    }

    public function test_inventory_supports_column_sorting_and_safe_fallback(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
        $fruit = Classification::create(['name' => 'Fruit']);
        $amber = Classification::create(['name' => 'Amber']);

        Plant::create(['classification_id' => $fruit->id, 'name' => 'Mango', 'price' => 300, 'stock_quantity' => 10]);
        Plant::create(['classification_id' => $amber->id, 'name' => 'Calamansi', 'price' => 50, 'stock_quantity' => 2]);
        Plant::create(['classification_id' => $fruit->id, 'name' => 'Avocado', 'price' => 150, 'stock_quantity' => 25]);

        $this->actingAs($user)
            ->get('/inventory?sort=price&dir=desc')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Inventory/Index')
                ->where('filters.sort', 'price')
                ->where('filters.dir', 'desc')
                ->where('plants.data.0.name', 'Mango')
                ->where('plants.data.2.name', 'Calamansi')
            );

        $this->actingAs($user)
            ->get('/inventory?sort=stock_quantity&dir=asc')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('plants.data.0.name', 'Calamansi')
                ->where('plants.data.2.name', 'Avocado')
            );

        $this->actingAs($user)
            ->get('/inventory?sort=classification&dir=asc')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('plants.data.0.name', 'Calamansi')
                ->where('plants.data.1.name', 'Avocado')
            );

        $this->actingAs($user)
            ->get('/inventory?sort=invalid_col&dir=invalid')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.sort', 'name')
                ->where('filters.dir', 'asc')
                ->where('plants.data.0.name', 'Avocado')
            );
    }

    public function test_plant_sizing_defaults_duplicate_check_filter_and_sort(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
        $fruit = Classification::create(['name' => 'Grafted']);

        // Creating a plant without explicit size defaults to Medium
        $this->actingAs($user)
            ->post('/inventory', [
                'classification_id' => $fruit->id,
                'name' => 'Chico',
                'price' => 200,
            ])
            ->assertSessionHas('success');

        $chicoMed = Plant::where('name', 'Chico')->where('size', 'Medium')->firstOrFail();
        $this->assertSame('Medium', $chicoMed->size);

        // Same name + same size is blocked
        $this->actingAs($user)
            ->post('/inventory', [
                'classification_id' => $fruit->id,
                'name' => 'chico',
                'size' => 'Medium',
                'price' => 220,
            ])
            ->assertSessionHasErrors('name');

        // Same name + different size is allowed
        $this->actingAs($user)
            ->post('/inventory', [
                'classification_id' => $fruit->id,
                'name' => 'Chico',
                'size' => 'XL',
                'price' => 300,
            ])
            ->assertSessionHas('success');

        $chicoXl = Plant::where('name', 'Chico')->where('size', 'XL')->firstOrFail();
        $this->assertSame('XL', $chicoXl->size);

        // Editing size works, including setting size to null (e.g. non-plant item)
        $this->actingAs($user)
            ->put("/inventory/{$chicoXl->id}", [
                'classification_id' => $fruit->id,
                'name' => 'Chico',
                'size' => 'Large',
                'price' => 280,
                'stock_quantity' => 0,
            ])
            ->assertSessionHas('success');
        $this->assertSame('Large', $chicoXl->fresh()->size);

        $this->actingAs($user)
            ->post('/inventory', [
                'classification_id' => $fruit->id,
                'name' => 'Garden Soil',
                'size' => null,
                'price' => 200,
            ])
            ->assertSessionHas('success');
        $this->assertNull(Plant::where('name', 'Garden Soil')->firstOrFail()->size);

        // Filter by size and sort by size
        $this->actingAs($user)
            ->get('/inventory?size=Large')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.size', 'Large')
                ->has('plants.data', 1)
                ->where('plants.data.0.name', 'Chico')
                ->where('plants.data.0.size', 'Large')
            );

        $this->actingAs($user)
            ->get('/inventory?size=none')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->has('plants.data', 1)
                ->where('plants.data.0.name', 'Garden Soil')
            );

        $this->actingAs($user)
            ->get('/inventory?sort=size&dir=desc')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.sort', 'size')
                ->where('filters.dir', 'desc')
                ->where('plants.data.0.size', 'Medium')
            );
    }
}

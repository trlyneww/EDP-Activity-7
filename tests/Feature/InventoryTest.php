<?php

namespace Tests\Feature;

use App\Models\Classification;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Plant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

        $this->actingAs($user)
            ->post('/inventory', [
                'classification_id' => $class->id,
                'name' => 'Basil',
                'price' => 120,
                'cost_price' => 50,
                'stock_quantity' => 15,
            ])
            ->assertSessionHas('success');

        $plant = Plant::where('name', 'Basil')->firstOrFail();

        $this->actingAs($user)
            ->post("/inventory/{$plant->id}/restock", [
                'quantity' => 5,
                'cost_price' => 60,
            ])
            ->assertSessionHas('success');

        $plant->refresh();
        $this->assertSame(20, $plant->stock_quantity);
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
}

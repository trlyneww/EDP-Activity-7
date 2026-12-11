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

class OrdersTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_list_create_update_status_and_delete_order_with_stock_reconciliation(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
        $class = Classification::create(['name' => 'Trees']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Mango',
            'price' => 300,
            'pickup_price' => 250,
            'discounted_price' => 220,
            'cost_price' => 100,
            'stock_quantity' => 20,
        ]);
        $customer = Customer::create(['first_name' => 'Maria', 'last_name' => 'Cruz', 'lead_status' => 'converted']);
        $staff = Personnel::create(['first_name' => 'Leo', 'last_name' => 'Tan', 'status' => 'active']);

        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'personnel_id' => $staff->id,
                'ordered_at' => '2026-12-05',
                'status' => 'will_order',
                'price_type' => 'discounted',
                'order_discount' => 20,
                'commission_rate' => 0.10,
                'items' => [
                    ['plant_id' => $plant->id, 'quantity' => 3, 'item_discount' => 10],
                ],
            ])
            ->assertSessionHas('success');

        // Pending orders must NOT deduct stock until delivered/completed.
        $this->assertSame(20, $plant->fresh()->stock_quantity);

        $order = Order::with('items')->firstOrFail();
        $this->assertFalse($order->stock_deducted);
        $this->assertEquals(210.0, (float) $order->items[0]->unit_price); // 220 - 10 bulk disc
        $this->assertEquals(10.0, (float) $order->items[0]->item_discount);
        $this->assertEquals(0.0, (float) $order->commission_amount); // no commission until delivered

        $this->actingAs($user)
            ->get('/orders')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Index')
                ->has('orders.data', 1)
                ->where('orders.data.0.items.0.base_unit_price', 220)
                ->where('orders.data.0.items.0.item_discount', 10)
            );

        $this->actingAs($user)
            ->patch("/orders/{$order->id}/status", ['status' => 'delivered'])
            ->assertSessionHas('success');
        $order->refresh();
        $this->assertSame('delivered', $order->status);
        $this->assertTrue($order->stock_deducted);
        $this->assertSame(17, $plant->fresh()->stock_quantity);
        // ((3 * 210 - 20) - 3 * 100) * 0.10 = (610 - 300) * 0.10 = 31.0
        $this->assertEquals(31.0, (float) $order->commission_amount);

        // Editing with base_unit_price + item_discount must not double-discount
        $this->actingAs($user)
            ->put("/orders/{$order->id}", [
                'customer_id' => $customer->id,
                'personnel_id' => $staff->id,
                'ordered_at' => '2026-12-05',
                'status' => 'delivered',
                'price_type' => 'pickup',
                'order_discount' => 0,
                'commission_rate' => 0.10,
                'items' => [
                    ['plant_id' => $plant->id, 'quantity' => 3, 'unit_price' => 250, 'item_discount' => 20],
                ],
            ])
            ->assertSessionHas('success');
        $order->refresh()->load('items');
        $this->assertSame(17, $plant->fresh()->stock_quantity);
        $this->assertEquals(230.0, (float) $order->items[0]->unit_price);
        $this->assertEquals(20.0, (float) $order->items[0]->item_discount);

        $this->actingAs($user)
            ->delete("/orders/{$order->id}")
            ->assertSessionHas('success');
        $this->assertSame(20, $plant->fresh()->stock_quantity);
        $this->assertDatabaseCount('orders', 0);

        // Creating and deleting a pending order leaves stock untouched
        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'ordered_at' => '2026-12-06',
                'status' => 'will_order',
                'price_type' => 'retail',
                'items' => [
                    ['plant_id' => $plant->id, 'quantity' => 4],
                ],
            ])
            ->assertSessionHas('success');
        $this->assertSame(20, $plant->fresh()->stock_quantity);

        $pendingOrder = Order::firstOrFail();
        $this->actingAs($user)
            ->delete("/orders/{$pendingOrder->id}")
            ->assertSessionHas('success');
        $this->assertSame(20, $plant->fresh()->stock_quantity);
    }

    public function test_orders_support_column_sorting(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
        $class = Classification::create(['name' => 'Trees']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Mango',
            'price' => 100,
            'cost_price' => 40,
            'stock_quantity' => 50,
        ]);
        $zara = Customer::create(['first_name' => 'Zara', 'last_name' => 'Lim', 'lead_status' => 'converted']);
        $ana = Customer::create(['first_name' => 'Ana', 'last_name' => 'Reyes', 'lead_status' => 'new']);

        $small = Order::create([
            'customer_id' => $zara->id,
            'ordered_at' => '2026-12-01',
            'status' => 'will_order',
            'price_type' => 'retail',
        ]);
        $small->items()->create(['plant_id' => $plant->id, 'quantity' => 1, 'unit_price' => 100, 'cost_price' => 40]);

        $large = Order::create([
            'customer_id' => $ana->id,
            'ordered_at' => '2026-12-02',
            'status' => 'delivered',
            'price_type' => 'retail',
        ]);
        $large->items()->create(['plant_id' => $plant->id, 'quantity' => 5, 'unit_price' => 100, 'cost_price' => 40]);

        $this->actingAs($user)
            ->get('/orders?sort=net_total&dir=desc')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Index')
                ->where('filters.sort', 'net_total')
                ->where('filters.dir', 'desc')
                ->where('orders.data.0.id', $large->id)
                ->where('orders.data.1.id', $small->id)
            );

        $this->actingAs($user)
            ->get('/orders?sort=customer&dir=asc')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.data.0.id', $large->id)
                ->where('orders.data.1.id', $small->id)
            );

        $this->actingAs($user)
            ->get('/orders?sort=items_qty&dir=asc')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.data.0.id', $small->id)
            );

        $this->actingAs($user)
            ->get('/orders?sort=status&dir=asc')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.data.0.status', 'delivered')
            );
    }

    public function test_orders_can_be_sorted_and_searched_by_customer_address(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
        $class = Classification::create(['name' => 'Trees']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Calamansi',
            'price' => 100,
            'cost_price' => 40,
            'stock_quantity' => 20,
        ]);

        $sorsogonCustomer = Customer::create([
            'first_name' => 'Juan',
            'last_name' => 'Cruz',
            'address' => 'Sorsogon, Bulan',
            'lead_status' => 'converted',
        ]);
        $albayCustomer = Customer::create([
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'address' => 'Albay, Legazpi',
            'lead_status' => 'converted',
        ]);
        $naCustomer = Customer::create([
            'first_name' => 'Noel',
            'last_name' => 'Bautista',
            'address' => 'N/A',
            'lead_status' => 'converted',
        ]);

        $sorsogonOrder = Order::create([
            'customer_id' => $sorsogonCustomer->id,
            'ordered_at' => '2026-12-01',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $sorsogonOrder->items()->create(['plant_id' => $plant->id, 'quantity' => 1, 'unit_price' => 100, 'cost_price' => 40]);

        $albayOrder = Order::create([
            'customer_id' => $albayCustomer->id,
            'ordered_at' => '2026-12-02',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $albayOrder->items()->create(['plant_id' => $plant->id, 'quantity' => 1, 'unit_price' => 100, 'cost_price' => 40]);

        $naOrder = Order::create([
            'customer_id' => $naCustomer->id,
            'ordered_at' => '2026-12-03',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $naOrder->items()->create(['plant_id' => $plant->id, 'quantity' => 1, 'unit_price' => 100, 'cost_price' => 40]);

        $this->actingAs($user)
            ->get('/orders?sort=address&dir=asc')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Index')
                ->where('filters.sort', 'address')
                ->where('filters.dir', 'asc')
                ->where('orders.data.0.id', $albayOrder->id)
                ->where('orders.data.0.customer_address', 'Albay, Legazpi')
                ->where('orders.data.1.id', $sorsogonOrder->id)
                ->where('orders.data.2.id', $naOrder->id)
            );

        $this->actingAs($user)
            ->get('/orders?search=Sorsogon')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->has('orders.data', 1)
                ->where('orders.data.0.id', $sorsogonOrder->id)
            );
    }
}

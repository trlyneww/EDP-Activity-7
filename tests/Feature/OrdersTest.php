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
            'reseller_price' => 220,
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
                'price_type' => 'reseller',
                'order_discount' => 20,
                'commission_rate' => 0.10,
                'items' => [
                    ['plant_id' => $plant->id, 'quantity' => 3],
                ],
            ])
            ->assertSessionHas('success');

        $this->assertSame(17, $plant->fresh()->stock_quantity);

        $order = Order::firstOrFail();
        $this->assertEquals(0.0, (float) $order->commission_amount); // no commission until delivered

        $this->actingAs($user)
            ->get('/orders')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Index')
                ->has('orders.data', 1)
            );

        $this->actingAs($user)
            ->patch("/orders/{$order->id}/status", ['status' => 'delivered'])
            ->assertSessionHas('success');
        $order->refresh();
        $this->assertSame('delivered', $order->status);
        $this->assertEquals(34.0, (float) $order->commission_amount); // ((3*220 - 20) - 3*100) * 0.10

        $this->actingAs($user)
            ->delete("/orders/{$order->id}")
            ->assertSessionHas('success');
        $this->assertSame(20, $plant->fresh()->stock_quantity);
        $this->assertDatabaseCount('orders', 0);
    }
}

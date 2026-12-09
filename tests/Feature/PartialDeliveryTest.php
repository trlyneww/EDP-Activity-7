<?php

namespace Tests\Feature;

use App\Models\Classification;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\DeliveryOrderItem;
use App\Models\InventoryStockLot;
use App\Models\Order;
use App\Models\Personnel;
use App\Models\Plant;
use App\Models\User;
use App\Services\DeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PartialDeliveryTest extends TestCase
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

    public function test_multi_trip_partial_delivery_tracks_stock_revenue_and_remaining_planner_items(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Grafted']);

        $mango = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Mango',
            'price' => 200,
            'cost_price' => 100,
            'stock_quantity' => 10,
        ]);

        $calamansi = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Calamansi',
            'price' => 150,
            'cost_price' => 70,
            'stock_quantity' => 10,
        ]);

        $customer = Customer::create([
            'first_name' => 'Rosa',
            'last_name' => 'Santos',
            'address' => 'Albay, Legazpi',
            'lead_status' => 'converted',
        ]);

        $handler = Personnel::create([
            'first_name' => 'Blay',
            'last_name' => 'Tuazon',
            'role' => 'sales_handler',
            'default_commission_rate' => 0.10,
            'status' => 'active',
        ]);

        $driver = Personnel::create([
            'first_name' => 'Leo',
            'last_name' => 'Tan',
            'role' => 'driver',
            'default_trip_fee' => 500,
            'status' => 'active',
        ]);

        // Full order gross = 3*200 + 2*150 = 900, discount = 100 -> full net = 800
        $order = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $handler->id,
            'ordered_at' => '2026-12-08',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
            'order_discount' => 100,
            'commission_rate' => 0.10,
        ]);
        $mangoItem = $order->items()->create([
            'plant_id' => $mango->id,
            'quantity' => 3,
            'delivered_quantity' => 0,
            'unit_price' => 200,
            'cost_price' => 100,
        ]);
        $calamansiItem = $order->items()->create([
            'plant_id' => $calamansi->id,
            'quantity' => 2,
            'delivered_quantity' => 0,
            'unit_price' => 150,
            'cost_price' => 70,
        ]);

        // Schedule Trip #1
        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-12-09',
                'area' => 'Albay',
                'personnel_id' => $driver->id,
                'status' => 'scheduled',
                'order_ids' => [$order->id],
            ])
            ->assertRedirect('/orders?tab=deliveries');

        $trip1 = Delivery::where('delivery_date', '2026-12-09')->firstOrFail();

        // Stock must remain untouched before completion
        $this->assertSame(10, $mango->fresh()->stock_quantity);
        $this->assertSame(10, $calamansi->fresh()->stock_quantity);

        // Complete Trip #1: deliver all 3 Mango, 0 Calamansi (forgotten)
        $this->actingAs($user)
            ->post("/deliveries/{$trip1->id}/complete", [
                'personnel_id' => $driver->id,
                'driver_fee' => 100,
                'other_expenses' => 0,
                'delivery_date' => '2026-12-09',
                'delivered_items' => [
                    ['order_item_id' => $mangoItem->id, 'quantity' => 3],
                    ['order_item_id' => $calamansiItem->id, 'quantity' => 0],
                ],
            ])
            ->assertRedirect('/orders?tab=deliveries');

        $order->refresh();
        $this->assertSame('partially_delivered', $order->status);
        $this->assertNull($order->delivery_id);
        $this->assertSame(3, $mangoItem->fresh()->delivered_quantity);
        $this->assertSame(0, $calamansiItem->fresh()->delivered_quantity);

        // Only Mango deducted from stock
        $this->assertSame(7, $mango->fresh()->stock_quantity);
        $this->assertSame(10, $calamansi->fresh()->stock_quantity);

        // Only Mango logged on Trip #1 delivery_order_items
        $trip1Items = DeliveryOrderItem::where('delivery_id', $trip1->id)->get();
        $this->assertCount(1, $trip1Items);
        $this->assertSame($mangoItem->id, $trip1Items->first()->order_item_id);
        $this->assertSame(3, $trip1Items->first()->quantity);

        // Delivery Planner must still show this order with only 2 Calamansi remaining
        $this->actingAs($user)
            ->get('/orders?tab=deliveries')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('deliveryCandidates', 1)
                ->where('deliveryCandidates.0.id', $order->id)
                ->where('deliveryCandidates.0.status', 'partially_delivered')
                ->where('deliveryCandidates.0.remaining_qty', 2)
                ->where('deliveryCandidates.0.delivered_qty', 3)
                ->has('deliveryCandidates.0.items', 2)
                ->where('deliveryCandidates.0.items.0.remaining_quantity', 0)
                ->where('deliveryCandidates.0.items.1.plant_name', 'Calamansi')
                ->where('deliveryCandidates.0.items.1.remaining_quantity', 2)
            );

        // Reports (sales summary) counts only realized revenue (600 - 66.67 = 533.33) and 3 plants
        $this->actingAs($user)
            ->get('/reports?tab=sales&date_from=2026-12-08&date_to=2026-12-08')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.order_count', 1)
                ->where('summary.units_sold', 3)
                ->where('summary.net_revenue', fn ($val) => abs((float) $val - 533.33) < 0.05)
                ->where('summary.cost', 300)
            );

        // Complete Trip #2 directly via POST /deliveries with remaining 2 Calamansi
        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-12-10',
                'area' => 'Albay',
                'personnel_id' => $driver->id,
                'driver_fee' => 50,
                'other_expenses' => 0,
                'status' => 'completed',
                'order_ids' => [$order->id],
                'delivered_items' => [
                    ['order_item_id' => $calamansiItem->id, 'quantity' => 2],
                ],
            ])
            ->assertRedirect('/orders?tab=deliveries');

        $trip2 = Delivery::where('delivery_date', '2026-12-10')->firstOrFail();

        $order->refresh();
        $this->assertSame('delivered', $order->status);
        $this->assertSame($trip2->id, $order->delivery_id);
        $this->assertSame(3, $mangoItem->fresh()->delivered_quantity);
        $this->assertSame(2, $calamansiItem->fresh()->delivered_quantity);
        $this->assertSame(8, $calamansi->fresh()->stock_quantity);

        // Delivery Planner should now have no pending candidates
        $this->actingAs($user)
            ->get('/orders?tab=deliveries')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('deliveryCandidates', 0));

        // Combined trips sum cleanly without double-counting
        $trips = collect(app(DeliveryService::class)->listDeliveries());
        $listedTrip1 = $trips->firstWhere('id', $trip1->id);
        $listedTrip2 = $trips->firstWhere('id', $trip2->id);

        $this->assertSame(3, $listedTrip1['total_plants']);
        $this->assertSame(2, $listedTrip2['total_plants']);
        $combinedRevenue = (float) $listedTrip1['total_revenue'] + (float) $listedTrip2['total_revenue'];
        $this->assertEqualsWithDelta(800.0, $combinedRevenue, 0.05);

        // Full order revenue in Reports now equals 800 and 5 plants
        $this->actingAs($user)
            ->get('/reports?tab=sales&date_from=2026-12-08&date_to=2026-12-08')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.units_sold', 5)
                ->where('summary.net_revenue', fn ($val) => abs((float) $val - 800.0) < 0.05)
                ->where('summary.cost', 440)
            );
    }

    public function test_zero_delivered_order_returns_to_waiting_delivery_with_no_stock_change(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Grafted']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Santol',
            'price' => 120,
            'cost_price' => 60,
            'stock_quantity' => 10,
        ]);

        $customerA = Customer::create(['first_name' => 'Ana', 'last_name' => 'One', 'address' => 'Albay, Legazpi', 'lead_status' => 'converted']);
        $customerB = Customer::create(['first_name' => 'Ben', 'last_name' => 'Two', 'address' => 'Albay, Daraga', 'lead_status' => 'converted']);

        $orderA = Order::create([
            'customer_id' => $customerA->id,
            'ordered_at' => '2026-12-09',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $itemA = $orderA->items()->create(['plant_id' => $plant->id, 'quantity' => 2, 'delivered_quantity' => 0, 'unit_price' => 120, 'cost_price' => 60]);

        $orderB = Order::create([
            'customer_id' => $customerB->id,
            'ordered_at' => '2026-12-09',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $itemB = $orderB->items()->create(['plant_id' => $plant->id, 'quantity' => 3, 'delivered_quantity' => 0, 'unit_price' => 120, 'cost_price' => 60]);

        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-12-09',
                'area' => 'Albay',
                'status' => 'completed',
                'driver_fee' => 200,
                'order_ids' => [$orderA->id, $orderB->id],
                'delivered_items' => [
                    ['order_item_id' => $itemA->id, 'quantity' => 2],
                    ['order_item_id' => $itemB->id, 'quantity' => 0],
                ],
            ])
            ->assertRedirect('/orders?tab=deliveries');

        $trip = Delivery::firstOrFail();

        $this->assertSame('delivered', $orderA->fresh()->status);
        $this->assertSame($trip->id, $orderA->fresh()->delivery_id);

        $this->assertSame('waiting_delivery', $orderB->fresh()->status);
        $this->assertNull($orderB->fresh()->delivery_id);
        $this->assertSame(0, $itemB->fresh()->delivered_quantity);
        $this->assertSame(8, $plant->fresh()->stock_quantity);
        $this->assertDatabaseMissing('delivery_order_items', [
            'delivery_id' => $trip->id,
            'order_id' => $orderB->id,
        ]);
    }

    public function test_standalone_partial_fulfillment_revert_and_close_partial_with_fifo_lots(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Grafted']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Durian',
            'price' => 300,
            'cost_price' => 120,
            'stock_quantity' => 5,
        ]);

        $lot = InventoryStockLot::create([
            'plant_id' => $plant->id,
            'initial_qty' => 5,
            'remaining_qty' => 5,
            'unit_cost' => 120,
            'received_at' => '2026-12-01',
        ]);

        $customer = Customer::create([
            'first_name' => 'Cara',
            'last_name' => 'Diaz',
            'address' => 'Camarines Sur, Naga',
            'lead_status' => 'converted',
        ]);

        $order = Order::create([
            'customer_id' => $customer->id,
            'ordered_at' => '2026-12-09',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $item = $order->items()->create([
            'plant_id' => $plant->id,
            'quantity' => 3,
            'delivered_quantity' => 0,
            'unit_price' => 300,
            'cost_price' => 120,
        ]);

        // Mark 2 of 3 delivered
        $this->actingAs($user)
            ->patch("/orders/{$order->id}/fulfillment", [
                'items' => [
                    ['order_item_id' => $item->id, 'delivered_quantity' => 2],
                ],
            ])
            ->assertRedirect();

        $this->assertSame('partially_delivered', $order->fresh()->status);
        $this->assertSame(2, $item->fresh()->delivered_quantity);
        $this->assertSame(3, $plant->fresh()->stock_quantity);
        $this->assertSame(3, $lot->fresh()->remaining_qty);

        // Reduce delivered_quantity back from 2 to 1 -> must restore 1 unit to plant & lot
        $this->actingAs($user)
            ->patch("/orders/{$order->id}/fulfillment", [
                'items' => [
                    ['order_item_id' => $item->id, 'delivered_quantity' => 1],
                ],
            ])
            ->assertRedirect();

        $this->assertSame('partially_delivered', $order->fresh()->status);
        $this->assertSame(1, $item->fresh()->delivered_quantity);
        $this->assertSame(4, $plant->fresh()->stock_quantity);
        $this->assertSame(4, $lot->fresh()->remaining_qty);

        // Close & cancel leftover -> trims ordered quantity from 3 to 1 and marks delivered
        $this->actingAs($user)
            ->post("/orders/{$order->id}/close-partial")
            ->assertRedirect();

        $order->refresh();
        $item->refresh();
        $this->assertSame('delivered', $order->status);
        $this->assertSame(1, $item->quantity);
        $this->assertSame(1, $item->delivered_quantity);
        $this->assertSame(4, $plant->fresh()->stock_quantity);
        $this->assertSame(4, $lot->fresh()->remaining_qty);
    }
}

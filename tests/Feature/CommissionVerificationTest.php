<?php

namespace Tests\Feature;

use App\Models\Classification;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\InventoryStockLot;
use App\Models\Order;
use App\Models\Personnel;
use App\Models\Plant;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CommissionVerificationTest extends TestCase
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

    public function test_pending_orders_and_scheduled_deliveries_register_zero_personnel_income(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Fruit']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Avocado',
            'price' => 300,
            'cost_price' => 120,
            'stock_quantity' => 20,
        ]);
        $customer = Customer::create([
            'first_name' => 'Lorna',
            'last_name' => 'Vega',
            'address' => 'Albay, Legazpi',
            'lead_status' => 'converted',
        ]);
        $seller = Personnel::create([
            'first_name' => 'Blanidel',
            'last_name' => 'Tuazon',
            'role' => 'sales_handler',
            'default_commission_rate' => 0.10,
            'status' => 'active',
        ]);
        $attendant = Personnel::create([
            'first_name' => 'Nena',
            'last_name' => 'Cruz',
            'role' => 'sales_handler',
            'default_commission_rate' => 0.05,
            'status' => 'active',
        ]);
        $driver = Personnel::create([
            'first_name' => 'Kuya',
            'last_name' => 'Orgo',
            'role' => 'driver',
            'default_commission_rate' => 0.0,
            'default_trip_fee' => 1000,
            'status' => 'active',
        ]);

        foreach (['will_order', 'waiting_delivery', 'will_pickup', 'cancelled'] as $status) {
            $this->actingAs($user)
                ->post('/orders', [
                    'customer_id' => $customer->id,
                    'personnel_id' => $seller->id,
                    'commission_rate' => 0.10,
                    'secondary_personnel_id' => $status === 'will_pickup' ? $attendant->id : null,
                    'secondary_commission_rate' => $status === 'will_pickup' ? 0.05 : 0.0,
                    'ordered_at' => '2026-12-15',
                    'status' => $status,
                    'price_type' => $status === 'will_pickup' ? 'pickup' : 'retail',
                    'items' => [['plant_id' => $plant->id, 'quantity' => 2]],
                ])
                ->assertSessionHas('success');
        }

        // Schedule a bulk delivery (not yet completed)
        $waitingOrder = Order::where('status', 'waiting_delivery')->firstOrFail();
        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-12-16',
                'area' => 'Albay',
                'personnel_id' => $driver->id,
                'driver_fee' => 1000,
                'status' => 'scheduled',
                'order_ids' => [$waitingOrder->id],
            ])
            ->assertRedirect('/orders?tab=deliveries');

        // Zero commissions on every non-delivered order
        $this->assertEquals(0.0, (float) Order::sum('commission_amount'));
        $this->assertEquals(0.0, (float) Order::sum('secondary_commission_amount'));

        // Personnel summary and individual profiles report zero realized earnings
        $this->actingAs($user)
            ->get('/personnel')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.total_commissions', 0)
                ->where('summary.total_driver_fees', 0)
                ->where('summary.total_earnings', 0)
            );

        $this->actingAs($user)
            ->get("/personnel/{$seller->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.commission_total', 0)
                ->where('summary.total_earnings', 0)
                ->where('summary.pending_orders_count', 3)
            );

        $this->actingAs($user)
            ->get("/personnel/{$driver->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.driver_fee_total', 0)
                ->where('summary.trips_count', 0)
                ->where('summary.total_earnings', 0)
            );
    }

    public function test_individual_delivery_with_discounts_and_supplier_sourcing_calculates_profit_only_commission(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Grafted']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Sweet Mango',
            'price' => 300,
            'cost_price' => 100,
            'stock_quantity' => 1,
        ]);
        $supplier = Supplier::create(['name' => 'Bicol Growers', 'status' => 'active']);
        $customer = Customer::create([
            'first_name' => 'Rico',
            'last_name' => 'Diaz',
            'address' => 'Albay, Daraga',
            'lead_status' => 'converted',
        ]);
        $seller = Personnel::create([
            'first_name' => 'Blanidel',
            'last_name' => 'Tuazon',
            'role' => 'sales_handler',
            'default_commission_rate' => 0.10,
            'status' => 'active',
        ]);
        $driver = Personnel::create([
            'first_name' => 'Kuya',
            'last_name' => 'Orgo',
            'role' => 'driver',
            'default_commission_rate' => 0.0,
            'default_trip_fee' => 1000,
            'status' => 'active',
        ]);

        // 3 pcs * (300 - 20 bulk disc) = 840 gross; -40 order disc = 800 net
        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'personnel_id' => $seller->id,
                'commission_rate' => 0.10,
                'ordered_at' => '2026-12-15',
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'order_discount' => 40,
                'items' => [[
                    'plant_id' => $plant->id,
                    'quantity' => 3,
                    'unit_price' => 300,
                    'item_discount' => 20,
                ]],
            ])
            ->assertSessionHas('success');

        $order = Order::firstOrFail();
        $this->assertEquals(0.0, (float) $order->commission_amount);

        // Complete individual delivery: 1 own stock @ 100 + 2 sourced @ 160 = total cost 420 (140/ea)
        // Actual profit = 800 - 420 = 380 -> 10% commission = 38.00 (never 80.00 gross, unaffected by 1000 driver fee + 200 expenses)
        $this->actingAs($user)
            ->patch("/orders/{$order->id}/status", [
                'status' => 'delivered',
                'record_delivery' => true,
                'delivery_date' => '2026-12-16',
                'area' => 'Albay',
                'personnel_id' => $driver->id,
                'driver_fee' => 1000,
                'other_expenses' => 200,
                'sourcing' => [[
                    'plant_id' => $plant->id,
                    'supplier_id' => $supplier->id,
                    'quantity' => 2,
                    'unit_cost' => 160,
                ]],
            ])
            ->assertSessionHas('success');

        $order->refresh();
        $this->assertSame('delivered', $order->status);
        $this->assertEquals(38.0, (float) $order->commission_amount);

        $this->actingAs($user)
            ->get("/personnel/{$seller->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.eligible_profit', 380)
                ->where('summary.commission_total', 38)
                ->where('summary.total_earnings', 38)
            );

        $this->actingAs($user)
            ->get("/personnel/{$driver->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.trips_count', 1)
                ->where('summary.driver_fee_total', 1000)
                ->where('summary.total_earnings', 1000)
            );
    }

    public function test_multi_trip_partial_bulk_delivery_with_trip2_supplier_sourcing_preserves_trip1_cost_and_exact_cumulative_commission(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Grafted']);
        $plantX = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Rambutan',
            'price' => 250,
            'cost_price' => 100,
            'stock_quantity' => 1,
        ]);
        $plantY = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Calamansi',
            'price' => 200,
            'cost_price' => 100,
            'stock_quantity' => 5,
        ]);
        $supplier = Supplier::create(['name' => 'External Nursery', 'status' => 'active']);
        $customer = Customer::create([
            'first_name' => 'Nora',
            'last_name' => 'Lim',
            'address' => 'Albay, Tabaco',
            'lead_status' => 'converted',
        ]);
        $seller = Personnel::create([
            'first_name' => 'Blanidel',
            'last_name' => 'Tuazon',
            'role' => 'sales_handler',
            'default_commission_rate' => 0.10,
            'status' => 'active',
        ]);

        // Full gross = 2*250 + 2*200 = 900, discount = 100 -> full net = 800
        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'personnel_id' => $seller->id,
                'commission_rate' => 0.10,
                'ordered_at' => '2026-12-15',
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'order_discount' => 100,
                'items' => [
                    ['plant_id' => $plantX->id, 'quantity' => 2],
                    ['plant_id' => $plantY->id, 'quantity' => 2],
                ],
            ])
            ->assertSessionHas('success');

        $order = Order::with('items')->firstOrFail();
        $itemX = $order->items->firstWhere('plant_id', $plantX->id);
        $itemY = $order->items->firstWhere('plant_id', $plantY->id);

        // Trip 1: deliver 1 Plant X (own cost 100), 0 Plant Y
        // Proportional net = 250 - (100 * 250/900) = 222.2222; cost = 100; profit = 122.2222 -> 10% = 12.22
        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-12-16',
                'area' => 'Albay',
                'status' => 'completed',
                'driver_fee' => 500,
                'order_ids' => [$order->id],
                'delivered_items' => [
                    ['order_item_id' => $itemX->id, 'quantity' => 1],
                    ['order_item_id' => $itemY->id, 'quantity' => 0],
                ],
            ])
            ->assertRedirect('/orders?tab=deliveries');

        $order->refresh();
        $itemX->refresh();
        $this->assertSame('partially_delivered', $order->status);
        $this->assertEquals(100.0, (float) $itemX->cost_price);
        $this->assertEquals(12.22, (float) $order->commission_amount);

        // Schedule Trip 2 with supplier sourcing for the remaining 1 Plant X at 180
        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-12-17',
                'area' => 'Albay',
                'status' => 'scheduled',
                'order_ids' => [$order->id],
                'sourcing' => [[
                    'plant_id' => $plantX->id,
                    'supplier_id' => $supplier->id,
                    'quantity' => 1,
                    'unit_cost' => 180,
                ]],
            ])
            ->assertRedirect('/orders?tab=deliveries');

        $trip2 = Delivery::where('delivery_date', '2026-12-17')->firstOrFail();

        // Scheduling Trip 2 must NOT overwrite Trip 1's delivered cost on itemX or alter commission yet
        $this->assertEquals(100.0, (float) $itemX->fresh()->cost_price);
        $this->assertEquals(12.22, (float) $order->fresh()->commission_amount);

        // Complete Trip 2 (1 Plant X sourced @ 180 + 2 Plant Y own @ 100)
        // Cumulative cost: Plant X = (1*100 + 1*180) = 280 (140/ea), Plant Y = 2*100 = 200 -> total cost = 480
        // Cumulative net = 800 -> cumulative profit = 320 -> exact 10% commission = 32.00
        $this->actingAs($user)
            ->post("/deliveries/{$trip2->id}/complete", [
                'delivery_date' => '2026-12-17',
                'driver_fee' => 500,
            ])
            ->assertRedirect('/orders?tab=deliveries');

        $order->refresh();
        $itemX->refresh();
        $this->assertSame('delivered', $order->status);
        $this->assertEquals(140.0, (float) $itemX->cost_price);
        $this->assertEquals(32.0, (float) $order->commission_amount);
    }

    public function test_partial_status_guard_fifo_partial_revert_close_partial_and_loss_orders(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Rare']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Durian',
            'price' => 500,
            'cost_price' => 200,
            'stock_quantity' => 10,
        ]);
        $customer = Customer::create(['first_name' => 'Gino', 'last_name' => 'Reyes', 'lead_status' => 'converted']);
        $seller = Personnel::create([
            'first_name' => 'Blanidel',
            'last_name' => 'Tuazon',
            'role' => 'sales_handler',
            'default_commission_rate' => 0.10,
            'status' => 'active',
        ]);

        // 1. Patching status to partially_delivered with 0 delivered items must NOT award full commission
        $order = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $seller->id,
            'ordered_at' => '2026-12-15',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
            'order_discount' => 200,
            'commission_rate' => 0.10,
            'commission_amount' => 0,
        ]);
        $item = $order->items()->create([
            'plant_id' => $plant->id,
            'quantity' => 2,
            'delivered_quantity' => 0,
            'unit_price' => 500,
            'cost_price' => 200,
        ]);

        $this->actingAs($user)
            ->patch("/orders/{$order->id}/status", ['status' => 'partially_delivered'])
            ->assertSessionHas('success');
        $this->assertEquals(0.0, (float) $order->fresh()->commission_amount);

        // 2. Deliver 1 of 2: gross 500 - proportional disc 100 = 400 net; cost 200 -> profit 200 -> comm 20.00
        $this->actingAs($user)
            ->patch("/orders/{$order->id}/fulfillment", [
                'items' => [['order_item_id' => $item->id, 'delivered_quantity' => 1]],
            ])
            ->assertRedirect();
        $this->assertEquals(20.0, (float) $order->fresh()->commission_amount);

        // 3. Close partial (cancels leftover 1 pc): final order is 1 pc (gross 500 - full disc 200 = 300 net, cost 200 -> profit 100 -> comm 10.00)
        $this->actingAs($user)
            ->post("/orders/{$order->id}/close-partial")
            ->assertRedirect();
        $this->assertSame('delivered', $order->fresh()->status);
        $this->assertEquals(10.0, (float) $order->fresh()->commission_amount);

        // 4. FIFO partial revert recalculates remaining lot unit cost & profit-based commission
        $fifoPlant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Lanzones',
            'price' => 300,
            'cost_price' => 140,
            'stock_quantity' => 2,
        ]);
        InventoryStockLot::create([
            'plant_id' => $fifoPlant->id,
            'initial_qty' => 1,
            'remaining_qty' => 1,
            'unit_cost' => 80,
            'received_at' => '2026-12-01',
        ]);
        InventoryStockLot::create([
            'plant_id' => $fifoPlant->id,
            'initial_qty' => 1,
            'remaining_qty' => 1,
            'unit_cost' => 140,
            'received_at' => '2026-12-02',
        ]);

        $fifoOrder = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $seller->id,
            'ordered_at' => '2026-12-15',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
            'commission_rate' => 0.10,
            'commission_amount' => 0,
        ]);
        $fifoItem = $fifoOrder->items()->create([
            'plant_id' => $fifoPlant->id,
            'quantity' => 2,
            'delivered_quantity' => 0,
            'unit_price' => 300,
            'cost_price' => 140,
        ]);

        // Deliver 2 -> consumes Lot 1 (80) + Lot 2 (140) = 220 total cost -> profit 600 - 220 = 380 -> comm 38.00
        $this->actingAs($user)
            ->patch("/orders/{$fifoOrder->id}/fulfillment", [
                'items' => [['order_item_id' => $fifoItem->id, 'delivered_quantity' => 2]],
            ])
            ->assertRedirect();
        $this->assertEquals(38.0, (float) $fifoOrder->fresh()->commission_amount);

        // Reduce delivered qty from 2 -> 1 -> restores Lot 2 (140), leaving only Lot 1 (80) -> profit 300 - 80 = 220 -> comm 22.00
        $this->actingAs($user)
            ->patch("/orders/{$fifoOrder->id}/fulfillment", [
                'items' => [['order_item_id' => $fifoItem->id, 'delivered_quantity' => 1]],
            ])
            ->assertRedirect();
        $this->assertEquals(80.0, (float) $fifoItem->fresh()->cost_price);
        $this->assertEquals(22.0, (float) $fifoOrder->fresh()->commission_amount);

        // 5. Loss / zero-profit order earns 0.00 commission (never gross-based, never negative)
        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'personnel_id' => $seller->id,
                'commission_rate' => 0.10,
                'ordered_at' => '2026-12-15',
                'status' => 'delivered',
                'price_type' => 'retail',
                'order_discount' => 400, // gross 500 - disc 400 = net 100 < cost 200
                'items' => [['plant_id' => $plant->id, 'quantity' => 1]],
            ])
            ->assertSessionHas('success');

        $lossOrder = Order::orderByDesc('id')->firstOrFail();
        $this->assertEquals(0.0, (float) $lossOrder->commission_amount);
    }

    public function test_pickup_completion_requires_handler_and_respects_custom_rates_on_any_role(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Ornamental']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Monstera',
            'price' => 400,
            'pickup_price' => 350,
            'cost_price' => 150,
            'stock_quantity' => 10,
        ]);
        $customer = Customer::create(['first_name' => 'Tina', 'last_name' => 'Cruz', 'lead_status' => 'converted']);
        $seller = Personnel::create([
            'first_name' => 'Blanidel',
            'last_name' => 'Tuazon',
            'role' => 'sales_handler',
            'default_commission_rate' => 0.10,
            'status' => 'active',
        ]);
        $helper = Personnel::create([
            'first_name' => 'CJ',
            'last_name' => 'Tuazon',
            'role' => 'family_helper',
            'default_commission_rate' => 0.0,
            'status' => 'active',
        ]);

        // Create pick-up order with seller (10%) + family_helper with explicit custom 5% rate
        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'personnel_id' => $seller->id,
                'commission_rate' => 0.10,
                'secondary_personnel_id' => $helper->id,
                'secondary_commission_rate' => 0.05,
                'ordered_at' => '2026-12-15',
                'status' => 'will_pickup',
                'price_type' => 'pickup',
                'items' => [['plant_id' => $plant->id, 'quantity' => 2]],
            ])
            ->assertSessionHas('success');

        $pickupOrder = Order::firstOrFail();

        // Clearing Staff 1 to null on Nursery Pick-up completion is rejected
        $this->actingAs($user)
            ->patch("/orders/{$pickupOrder->id}/status", [
                'status' => 'delivered',
                'record_delivery' => false,
                'delivery_date' => '2026-12-15',
                'primary_personnel_id' => null,
                'primary_commission_rate' => 0,
            ])
            ->assertSessionHasErrors('primary_personnel_id');

        // Complete pick-up: net = 700, cost = 300, profit = 400 -> seller 10% = 40.00, helper 5% = 20.00
        $this->actingAs($user)
            ->patch("/orders/{$pickupOrder->id}/status", [
                'status' => 'delivered',
                'record_delivery' => false,
                'delivery_date' => '2026-12-15',
                'primary_personnel_id' => $seller->id,
                'primary_commission_rate' => 0.10,
                'secondary_personnel_id' => $helper->id,
                'secondary_commission_rate' => 0.05,
            ])
            ->assertSessionHas('success');

        $pickupOrder->refresh();
        $this->assertEquals(40.0, (float) $pickupOrder->commission_amount);
        $this->assertEquals(20.0, (float) $pickupOrder->secondary_commission_amount);

        // Bulk delivery also preserves an explicit custom rate (5%) assigned to a family_helper
        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'personnel_id' => $helper->id,
                'commission_rate' => 0.05,
                'ordered_at' => '2026-12-15',
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'items' => [['plant_id' => $plant->id, 'quantity' => 2]],
            ])
            ->assertSessionHas('success');

        $bulkOrder = Order::orderByDesc('id')->firstOrFail();
        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-12-16',
                'area' => 'Albay',
                'status' => 'completed',
                'order_ids' => [$bulkOrder->id],
            ])
            ->assertRedirect('/orders?tab=deliveries');

        // net = 800, cost = 300, profit = 500 -> custom 5% = 25.00
        $this->assertEquals(25.0, (float) $bulkOrder->fresh()->commission_amount);
    }
}

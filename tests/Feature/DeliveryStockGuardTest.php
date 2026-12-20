<?php

namespace Tests\Feature;

use App\Models\Classification;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\Personnel;
use App\Models\Plant;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeliveryStockGuardTest extends TestCase
{
    use RefreshDatabase;

    private function seedActors(): array
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);

        $class = Classification::create(['name' => 'Grafted']);

        $customer = Customer::create([
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'address' => 'Albay, Legazpi',
            'lead_status' => 'converted',
        ]);

        $handler = Personnel::create([
            'first_name' => 'Blanidel',
            'last_name' => 'Tuazon',
            'role' => 'sales_handler',
            'default_commission_rate' => 0.10,
            'status' => 'active',
        ]);

        $helper = Personnel::create([
            'first_name' => 'Jessa',
            'last_name' => 'Reyes',
            'role' => 'sales_handler',
            'default_commission_rate' => 0.05,
            'status' => 'active',
        ]);

        $driver = Personnel::create([
            'first_name' => 'Leo',
            'last_name' => 'Tan',
            'role' => 'driver',
            'default_trip_fee' => 1000,
            'status' => 'active',
        ]);

        $supplierA = Supplier::create([
            'name' => 'Bicol Nursery Partner A',
            'status' => 'active',
        ]);

        $supplierB = Supplier::create([
            'name' => 'Laguna Nursery Partner B',
            'status' => 'active',
        ]);

        return compact('user', 'class', 'customer', 'handler', 'helper', 'driver', 'supplierA', 'supplierB');
    }

    public function test_individual_delivery_blocks_zero_stock_and_partial_shortage_until_resolved(): void
    {
        extract($this->seedActors());

        $zeroPlant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Zero Stock Lanzones',
            'price' => 300,
            'cost_price' => 150,
            'stock_quantity' => 0,
        ]);

        $shortPlant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Short Stock Mango',
            'price' => 250,
            'cost_price' => 100,
            'stock_quantity' => 2,
        ]);

        $zeroOrder = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $handler->id,
            'ordered_at' => '2026-12-10',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
            'commission_rate' => 0.10,
        ]);
        $zeroOrder->items()->create([
            'plant_id' => $zeroPlant->id,
            'quantity' => 3,
            'unit_price' => 300,
            'cost_price' => 150,
        ]);

        // 1. 0-stock plant without supplier sourcing is blocked
        $this->actingAs($user)
            ->patch("/orders/{$zeroOrder->id}/status", [
                'status' => 'delivered',
                'record_delivery' => true,
                'delivery_date' => '2026-12-12',
                'area' => 'Albay',
                'personnel_id' => $driver->id,
                'driver_fee' => 500,
            ])
            ->assertSessionHasErrors('sourcing');

        $this->assertSame('waiting_delivery', $zeroOrder->fresh()->status);
        $this->assertEquals(0.0, (float) $zeroOrder->fresh()->commission_amount);
        $this->assertSame(0, Delivery::count());

        // 2. Partial shortage (2 in stock, 5 needed): sourcing only 2 leaves 1 unresolved -> blocked
        $shortOrder = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $handler->id,
            'ordered_at' => '2026-12-10',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
            'commission_rate' => 0.10,
        ]);
        $shortOrder->items()->create([
            'plant_id' => $shortPlant->id,
            'quantity' => 5,
            'unit_price' => 250,
            'cost_price' => 100,
        ]);

        $this->actingAs($user)
            ->patch("/orders/{$shortOrder->id}/status", [
                'status' => 'delivered',
                'record_delivery' => true,
                'delivery_date' => '2026-12-12',
                'area' => 'Albay',
                'personnel_id' => $driver->id,
                'driver_fee' => 500,
                'sourcing' => [
                    [
                        'plant_id' => $shortPlant->id,
                        'supplier_id' => $supplierA->id,
                        'quantity' => 2,
                        'unit_cost' => 120,
                    ],
                ],
            ])
            ->assertSessionHasErrors('sourcing');

        $this->assertSame('waiting_delivery', $shortOrder->fresh()->status);
        $this->assertSame(2, $shortPlant->fresh()->stock_quantity);
        $this->assertSame(0, Delivery::count());

        // 3. Resolving all 3 missing units via multi-supplier split (2 from A @ 120 + 1 from B @ 150) succeeds
        $this->actingAs($user)
            ->patch("/orders/{$shortOrder->id}/status", [
                'status' => 'delivered',
                'record_delivery' => true,
                'delivery_date' => '2026-12-12',
                'area' => 'Albay',
                'personnel_id' => $driver->id,
                'driver_fee' => 500,
                'sourcing' => [
                    [
                        'plant_id' => $shortPlant->id,
                        'supplier_id' => $supplierA->id,
                        'quantity' => 2,
                        'unit_cost' => 120,
                    ],
                    [
                        'plant_id' => $shortPlant->id,
                        'supplier_id' => $supplierB->id,
                        'quantity' => 1,
                        'unit_cost' => 150,
                    ],
                ],
            ])
            ->assertSessionHas('success');

        $shortOrder->refresh();
        $item = $shortOrder->items()->first();

        $this->assertSame('delivered', $shortOrder->status);
        $this->assertSame(0, $shortPlant->fresh()->stock_quantity); // only 2 own stock consumed
        $this->assertSame(2, (int) $item->stock_deducted_qty);
        // Blended unit cost: (2*100 + 2*120 + 1*150) / 5 = 590 / 5 = 118.0
        $this->assertEquals(118.0, (float) $item->cost_price);
        // Order profit: (5*250) - 590 = 1250 - 590 = 660 -> 10% commission = 66.0
        $this->assertEquals(66.0, (float) $shortOrder->commission_amount);
    }

    public function test_nursery_pickup_blocks_shortage_and_supports_supplier_sourcing_with_clean_revert(): void
    {
        extract($this->seedActors());

        $zeroPlant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Zero Stock Rambutan',
            'price' => 220,
            'pickup_price' => 200,
            'cost_price' => 100,
            'stock_quantity' => 0,
        ]);

        $shortPlant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Short Stock Calamansi',
            'price' => 180,
            'pickup_price' => 160,
            'cost_price' => 80,
            'stock_quantity' => 2,
        ]);

        $pickupOrder = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $handler->id,
            'ordered_at' => '2026-12-10',
            'status' => 'will_pickup',
            'price_type' => 'pickup',
            'commission_rate' => 0.10,
        ]);
        $pickupOrder->items()->create([
            'plant_id' => $zeroPlant->id,
            'quantity' => 2,
            'unit_price' => 200,
            'cost_price' => 100,
        ]);
        $pickupOrder->items()->create([
            'plant_id' => $shortPlant->id,
            'quantity' => 5,
            'unit_price' => 160,
            'cost_price' => 80,
        ]);

        // 1. Blocked without supplier sourcing
        $this->actingAs($user)
            ->patch("/orders/{$pickupOrder->id}/status", [
                'status' => 'delivered',
                'record_delivery' => false,
                'delivery_date' => '2026-12-12',
                'primary_personnel_id' => $handler->id,
                'primary_commission_rate' => 0.10,
                'secondary_personnel_id' => $helper->id,
                'secondary_commission_rate' => 0.05,
            ])
            ->assertSessionHasErrors('sourcing');

        $this->assertSame('will_pickup', $pickupOrder->fresh()->status);
        $this->assertSame(2, $shortPlant->fresh()->stock_quantity);
        $this->assertEquals(0.0, (float) $pickupOrder->fresh()->commission_amount);

        // 2. Succeeds when both shortages are resolved via external suppliers (including split on shortPlant)
        $this->actingAs($user)
            ->patch("/orders/{$pickupOrder->id}/status", [
                'status' => 'delivered',
                'record_delivery' => false,
                'delivery_date' => '2026-12-12',
                'primary_personnel_id' => $handler->id,
                'primary_commission_rate' => 0.10,
                'secondary_personnel_id' => $helper->id,
                'secondary_commission_rate' => 0.05,
                'sourcing' => [
                    [
                        'plant_id' => $zeroPlant->id,
                        'supplier_id' => $supplierA->id,
                        'quantity' => 2,
                        'unit_cost' => 130,
                    ],
                    [
                        'plant_id' => $shortPlant->id,
                        'supplier_id' => $supplierA->id,
                        'quantity' => 2,
                        'unit_cost' => 100,
                    ],
                    [
                        'plant_id' => $shortPlant->id,
                        'supplier_id' => $supplierB->id,
                        'quantity' => 1,
                        'unit_cost' => 110,
                    ],
                ],
            ])
            ->assertSessionHas('success');

        $pickupOrder->refresh();
        $zeroItem = $pickupOrder->items()->where('plant_id', $zeroPlant->id)->first();
        $shortItem = $pickupOrder->items()->where('plant_id', $shortPlant->id)->first();

        $this->assertSame('delivered', $pickupOrder->status);
        $this->assertSame(0, $zeroPlant->fresh()->stock_quantity);
        $this->assertSame(0, $shortPlant->fresh()->stock_quantity);
        $this->assertSame(0, (int) $zeroItem->stock_deducted_qty);
        $this->assertSame(2, (int) $shortItem->stock_deducted_qty);
        // Zero plant blended cost: 2*130 / 2 = 130.0
        $this->assertEquals(130.0, (float) $zeroItem->cost_price);
        // Short plant blended cost: (2*80 + 2*100 + 1*110) / 5 = 470 / 5 = 94.0
        $this->assertEquals(94.0, (float) $shortItem->cost_price);
        // Revenue = 2*200 + 5*160 = 400 + 800 = 1200; Cost = 260 + 470 = 730; Profit = 470
        // Primary 10% = 47.0; Secondary 5% = 23.5
        $this->assertEquals(47.0, (float) $pickupOrder->commission_amount);
        $this->assertEquals(23.5, (float) $pickupOrder->secondary_commission_amount);

        // 3. Reverting back to will_pickup restores ONLY own nursery stock (0 for zeroPlant, 2 for shortPlant)
        $this->actingAs($user)
            ->patch("/orders/{$pickupOrder->id}/status", [
                'status' => 'will_pickup',
            ])
            ->assertSessionHas('success');

        $this->assertSame(0, $zeroPlant->fresh()->stock_quantity);
        $this->assertSame(2, $shortPlant->fresh()->stock_quantity);
        $this->assertEquals(0.0, (float) $pickupOrder->fresh()->commission_amount);
        $this->assertEquals(0.0, (float) $pickupOrder->fresh()->secondary_commission_amount);
    }

    public function test_bulk_delivery_blocks_unresolved_shortages_but_allows_scheduling_partial_and_backfill(): void
    {
        extract($this->seedActors());

        $zeroPlant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Zero Stock Pomelo',
            'price' => 300,
            'cost_price' => 150,
            'stock_quantity' => 0,
        ]);

        $shortPlant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Short Stock Guyabano',
            'price' => 200,
            'cost_price' => 100,
            'stock_quantity' => 3,
        ]);

        $order = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $handler->id,
            'ordered_at' => '2026-12-10',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
            'commission_rate' => 0.10,
        ]);
        $zeroItem = $order->items()->create([
            'plant_id' => $zeroPlant->id,
            'quantity' => 2,
            'unit_price' => 300,
            'cost_price' => 150,
        ]);
        $shortItem = $order->items()->create([
            'plant_id' => $shortPlant->id,
            'quantity' => 5,
            'unit_price' => 200,
            'cost_price' => 100,
        ]);

        // 1. Direct "Log Completed Delivery" without sourcing is blocked
        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-12-12',
                'area' => 'Albay',
                'personnel_id' => $driver->id,
                'driver_fee' => 500,
                'status' => 'completed',
                'order_ids' => [$order->id],
            ])
            ->assertSessionHasErrors('sourcing');

        $this->assertSame(0, Delivery::count());
        $this->assertSame('waiting_delivery', $order->fresh()->status);

        // 2. Scheduling an upcoming trip WITHOUT sourcing is allowed
        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-12-15',
                'area' => 'Albay',
                'personnel_id' => $driver->id,
                'status' => 'scheduled',
                'order_ids' => [$order->id],
            ])
            ->assertRedirect('/orders?tab=deliveries')
            ->assertSessionHas('success');

        $scheduled = Delivery::firstOrFail();
        $this->assertSame('scheduled', $scheduled->status);

        // 3. Completing the scheduled trip without resolving shortages is blocked
        $this->actingAs($user)
            ->post("/deliveries/{$scheduled->id}/complete", [
                'personnel_id' => $driver->id,
                'driver_fee' => 500,
                'delivery_date' => '2026-12-15',
            ])
            ->assertSessionHasErrors('sourcing');

        $this->assertSame('scheduled', $scheduled->fresh()->status);
        $this->assertSame(3, $shortPlant->fresh()->stock_quantity);

        // 4. Completing as a PARTIAL delivery where zeroPlant is 0 (forgotten) and shortPlant is reduced to available stock (3) is allowed!
        $this->actingAs($user)
            ->post("/deliveries/{$scheduled->id}/complete", [
                'personnel_id' => $driver->id,
                'driver_fee' => 500,
                'delivery_date' => '2026-12-15',
                'delivered_items' => [
                    ['order_item_id' => $zeroItem->id, 'quantity' => 0],
                    ['order_item_id' => $shortItem->id, 'quantity' => 3],
                ],
            ])
            ->assertRedirect('/orders?tab=deliveries')
            ->assertSessionHas('success');

        $this->assertSame('completed', $scheduled->fresh()->status);
        $this->assertSame('partially_delivered', $order->fresh()->status);
        $this->assertSame(0, $shortPlant->fresh()->stock_quantity);
        $this->assertSame(0, (int) $zeroItem->fresh()->delivered_quantity);
        $this->assertSame(3, (int) $shortItem->fresh()->delivered_quantity);

        // 5. Completing remaining 2 zeroPlant + 2 shortPlant on a second trip requires sourcing all 4 remaining units (since both are now 0 stock)
        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-12-18',
                'area' => 'Albay',
                'personnel_id' => $driver->id,
                'driver_fee' => 400,
                'status' => 'completed',
                'order_ids' => [$order->id],
                'sourcing' => [
                    [
                        'plant_id' => $zeroPlant->id,
                        'supplier_id' => $supplierA->id,
                        'quantity' => 2,
                        'unit_cost' => 170,
                    ],
                    [
                        'plant_id' => $shortPlant->id,
                        'supplier_id' => $supplierB->id,
                        'quantity' => 2,
                        'unit_cost' => 120,
                    ],
                ],
            ])
            ->assertRedirect('/orders?tab=deliveries')
            ->assertSessionHas('success');

        $this->assertSame('delivered', $order->fresh()->status);
        $this->assertSame(2, (int) $zeroItem->fresh()->delivered_quantity);
        $this->assertSame(5, (int) $shortItem->fresh()->delivered_quantity);

        // 6. Historical backfill of an already-delivered order is still allowed even though zeroPlant is at 0 stock
        $historicalOrder = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $handler->id,
            'ordered_at' => '2026-10-05',
            'delivered_at' => '2026-10-05',
            'status' => 'delivered',
            'stock_deducted' => true,
            'price_type' => 'retail',
            'commission_rate' => 0.10,
            'commission_amount' => 30.0,
        ]);
        $historicalOrder->items()->create([
            'plant_id' => $zeroPlant->id,
            'quantity' => 2,
            'delivered_quantity' => 2,
            'unit_price' => 300,
            'cost_price' => 150,
        ]);

        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-10-05',
                'area' => 'Albay',
                'personnel_id' => $driver->id,
                'status' => 'completed',
                'order_ids' => [$historicalOrder->id],
            ])
            ->assertRedirect('/orders?tab=deliveries')
            ->assertSessionHas('success');

        $this->assertNotNull($historicalOrder->fresh()->delivery_id);
    }

    public function test_direct_delivered_order_creation_edit_and_fulfillment_block_unresolved_shortages(): void
    {
        extract($this->seedActors());

        $shortPlant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Short Stock Avocados',
            'price' => 260,
            'cost_price' => 120,
            'stock_quantity' => 1,
        ]);

        // 1. Direct POST /orders with status=delivered and qty > stock is blocked
        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'personnel_id' => $handler->id,
                'ordered_at' => '2026-12-12',
                'status' => 'delivered',
                'price_type' => 'retail',
                'items' => [
                    ['plant_id' => $shortPlant->id, 'quantity' => 3],
                ],
            ])
            ->assertSessionHasErrors('sourcing');

        $this->assertSame(0, Order::count());

        // 2. Creating as waiting_delivery works; editing status directly to delivered is blocked
        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'personnel_id' => $handler->id,
                'ordered_at' => '2026-12-12',
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'items' => [
                    ['plant_id' => $shortPlant->id, 'quantity' => 3],
                ],
            ])
            ->assertSessionHas('success');

        $order = Order::firstOrFail();
        $item = $order->items()->first();

        $this->actingAs($user)
            ->put("/orders/{$order->id}", [
                'customer_id' => $customer->id,
                'personnel_id' => $handler->id,
                'ordered_at' => '2026-12-12',
                'status' => 'delivered',
                'price_type' => 'retail',
                'items' => [
                    ['plant_id' => $shortPlant->id, 'quantity' => 3],
                ],
            ])
            ->assertSessionHasErrors('sourcing');

        $this->assertSame('waiting_delivery', $order->fresh()->status);

        // 3. Standalone partial fulfillment increasing delivered qty past available stock (1) is blocked
        $this->actingAs($user)
            ->patch("/orders/{$order->id}/fulfillment", [
                'items' => [
                    ['order_item_id' => $item->id, 'delivered_quantity' => 2],
                ],
            ])
            ->assertSessionHasErrors('sourcing');

        $this->assertSame(0, (int) $item->fresh()->delivered_quantity);

        // 4. Delivering within available stock (1) via partial fulfillment succeeds
        $this->actingAs($user)
            ->patch("/orders/{$order->id}/fulfillment", [
                'items' => [
                    ['order_item_id' => $item->id, 'delivered_quantity' => 1],
                ],
            ])
            ->assertSessionHas('success');

        $this->assertSame('partially_delivered', $order->fresh()->status);
        $this->assertSame(1, (int) $item->fresh()->delivered_quantity);
        $this->assertSame(0, $shortPlant->fresh()->stock_quantity);
    }

    public function test_past_delivery_skip_stock_deduction_allows_zero_stock_bulk_delivery_with_own_and_supplier_split_and_clean_revert(): void
    {
        extract($this->seedActors());

        $plantA = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Legacy Zero Stock Chico',
            'price' => 200,
            'cost_price' => 60,
            'stock_quantity' => 0,
        ]);

        $plantB = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Legacy Partial Stock Mango',
            'price' => 250,
            'cost_price' => 90,
            'stock_quantity' => 2,
        ]);

        // Mirror legacy V1 migrated waiting_delivery order: stock_deducted=true and stock_deducted_qty=qty while delivered_quantity=0
        $order = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $handler->id,
            'ordered_at' => '2026-11-10',
            'status' => 'waiting_delivery',
            'stock_deducted' => true,
            'price_type' => 'retail',
            'commission_rate' => 0.10,
        ]);
        $itemA = $order->items()->create([
            'plant_id' => $plantA->id,
            'quantity' => 5,
            'delivered_quantity' => 0,
            'stock_deducted_qty' => 5,
            'unit_price' => 200,
            'cost_price' => 60,
        ]);
        $itemB = $order->items()->create([
            'plant_id' => $plantB->id,
            'quantity' => 4,
            'delivered_quantity' => 0,
            'stock_deducted_qty' => 4,
            'unit_price' => 250,
            'cost_price' => 90,
        ]);

        // Default (skip_stock_deduction omitted/false) still blocks
        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-11-14',
                'area' => 'Albay',
                'personnel_id' => $driver->id,
                'driver_fee' => 500,
                'status' => 'completed',
                'order_ids' => [$order->id],
                'sourcing' => [
                    [
                        'plant_id' => $plantA->id,
                        'supplier_id' => $supplierA->id,
                        'quantity' => 2,
                        'unit_cost' => 80,
                    ],
                ],
            ])
            ->assertSessionHasErrors('sourcing');

        $this->assertSame('waiting_delivery', $order->fresh()->status);

        // Past delivery mode allows 3 Own + 2 Supplier A for Plant A, and 4 Own for Plant B, without touching shelf stock
        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-11-14',
                'area' => 'Albay',
                'personnel_id' => $driver->id,
                'driver_fee' => 500,
                'status' => 'completed',
                'skip_stock_deduction' => true,
                'order_ids' => [$order->id],
                'sourcing' => [
                    [
                        'plant_id' => $plantA->id,
                        'supplier_id' => $supplierA->id,
                        'quantity' => 2,
                        'unit_cost' => 80,
                    ],
                ],
            ])
            ->assertRedirect('/orders?tab=deliveries')
            ->assertSessionHas('success');

        $order->refresh();
        $itemA->refresh();
        $itemB->refresh();

        $this->assertSame('delivered', $order->status);
        $this->assertSame(0, $plantA->fresh()->stock_quantity);
        $this->assertSame(2, $plantB->fresh()->stock_quantity); // untouched
        $this->assertSame(0, (int) $itemA->stock_deducted_qty);
        $this->assertSame(0, (int) $itemB->stock_deducted_qty);
        // Plant A blended cost: (3*60 + 2*80) / 5 = 340 / 5 = 68.0
        $this->assertEquals(68.0, (float) $itemA->cost_price);
        // Plant B cost stays at own cost: 90.0
        $this->assertEquals(90.0, (float) $itemB->cost_price);
        // Revenue: 5*200 + 4*250 = 2000; Cost: 340 + 360 = 700; Profit: 1300; Commission (10%): 130.0
        $this->assertEquals(130.0, (float) $order->commission_amount);

        // Verify Delivery Revenue Sheet splits Plant A cleanly into Own Nursery (3 @ 60) + Supplier A (2 @ 80) and Plant B into Own Nursery (4 @ 90)
        $delivery = Delivery::firstOrFail();
        $sheet = app(\App\Services\DeliveryService::class)->buildTripRevenueSheet($delivery);
        $rowsByKey = collect($sheet['rows'])->keyBy(fn (array $r) => "{$r['plant_id']}:{$r['source_key']}");

        $this->assertCount(3, $sheet['rows']);
        $ownA = $rowsByKey->get("{$plantA->id}:own");
        $supA = $rowsByKey->get("{$plantA->id}:supplier_{$supplierA->id}");
        $ownB = $rowsByKey->get("{$plantB->id}:own");

        $this->assertNotNull($ownA);
        $this->assertSame(3, $ownA['qty']);
        $this->assertEquals(60.0, $ownA['unit_cost']);
        $this->assertNotNull($supA);
        $this->assertSame(2, $supA['qty']);
        $this->assertEquals(80.0, $supA['unit_cost']);
        $this->assertNotNull($ownB);
        $this->assertSame(4, $ownB['qty']);
        $this->assertEquals(90.0, $ownB['unit_cost']);

        // Reverting back to waiting_delivery must NOT restore phantom stock
        $this->actingAs($user)
            ->patch("/orders/{$order->id}/status", [
                'status' => 'waiting_delivery',
            ])
            ->assertSessionHas('success');

        $this->assertSame(0, $plantA->fresh()->stock_quantity);
        $this->assertSame(2, $plantB->fresh()->stock_quantity);
        $this->assertEquals(0.0, (float) $order->fresh()->commission_amount);
    }

    public function test_scheduled_trip_and_single_order_delivery_and_pickup_support_skip_stock_deduction(): void
    {
        extract($this->seedActors());

        $zeroPlant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Past Mode Lanzones',
            'price' => 200,
            'pickup_price' => 180,
            'cost_price' => 90,
            'stock_quantity' => 0,
        ]);

        $partialPlant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Past Mode Rambutan',
            'price' => 220,
            'pickup_price' => 200,
            'cost_price' => 60,
            'stock_quantity' => 3,
        ]);

        // 1. Scheduled trip completion with skip_stock_deduction=true
        $schedOrder = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $handler->id,
            'ordered_at' => '2026-11-11',
            'status' => 'waiting_delivery',
            'stock_deducted' => true,
            'price_type' => 'retail',
            'commission_rate' => 0.10,
        ]);
        $schedOrder->items()->create([
            'plant_id' => $zeroPlant->id,
            'quantity' => 2,
            'delivered_quantity' => 0,
            'stock_deducted_qty' => 2,
            'unit_price' => 200,
            'cost_price' => 90,
        ]);

        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-11-15',
                'area' => 'Albay',
                'personnel_id' => $driver->id,
                'status' => 'scheduled',
                'order_ids' => [$schedOrder->id],
            ])
            ->assertRedirect('/orders?tab=deliveries');

        $scheduled = Delivery::firstOrFail();

        // Default complete still blocks
        $this->actingAs($user)
            ->post("/deliveries/{$scheduled->id}/complete", [
                'personnel_id' => $driver->id,
                'driver_fee' => 400,
                'delivery_date' => '2026-11-15',
            ])
            ->assertSessionHasErrors('sourcing');

        // Completing with skip_stock_deduction=true succeeds and leaves stock at 0
        $this->actingAs($user)
            ->post("/deliveries/{$scheduled->id}/complete", [
                'personnel_id' => $driver->id,
                'driver_fee' => 400,
                'delivery_date' => '2026-11-15',
                'skip_stock_deduction' => true,
            ])
            ->assertRedirect('/orders?tab=deliveries')
            ->assertSessionHas('success');

        $this->assertSame('completed', $scheduled->fresh()->status);
        $this->assertSame('delivered', $schedOrder->fresh()->status);
        $this->assertSame(0, $zeroPlant->fresh()->stock_quantity);
        $this->assertSame(0, (int) $schedOrder->items()->first()->stock_deducted_qty);

        // 2. Single-order Delivery Trip with skip_stock_deduction=true
        $singleOrder = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $handler->id,
            'ordered_at' => '2026-11-12',
            'status' => 'waiting_delivery',
            'stock_deducted' => true,
            'price_type' => 'retail',
            'commission_rate' => 0.10,
        ]);
        $singleOrder->items()->create([
            'plant_id' => $partialPlant->id,
            'quantity' => 5,
            'delivered_quantity' => 0,
            'stock_deducted_qty' => 5,
            'unit_price' => 220,
            'cost_price' => 60,
        ]);

        // Default single-order delivery still blocks
        $this->actingAs($user)
            ->patch("/orders/{$singleOrder->id}/status", [
                'status' => 'delivered',
                'record_delivery' => true,
                'delivery_date' => '2026-11-16',
                'area' => 'Albay',
                'personnel_id' => $driver->id,
                'driver_fee' => 300,
            ])
            ->assertSessionHasErrors('sourcing');

        $this->actingAs($user)
            ->patch("/orders/{$singleOrder->id}/status", [
                'status' => 'delivered',
                'record_delivery' => true,
                'skip_stock_deduction' => true,
                'delivery_date' => '2026-11-16',
                'area' => 'Albay',
                'personnel_id' => $driver->id,
                'driver_fee' => 300,
            ])
            ->assertSessionHas('success');

        $this->assertSame('delivered', $singleOrder->fresh()->status);
        $this->assertNotNull($singleOrder->fresh()->delivery_id);
        $this->assertSame(3, $partialPlant->fresh()->stock_quantity); // unchanged
        $this->assertSame(0, (int) $singleOrder->items()->first()->stock_deducted_qty);

        // 3. Single-order Nursery Pick-up with skip_stock_deduction=true + Own & Supplier A split
        $pickupOrder = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $handler->id,
            'ordered_at' => '2026-11-13',
            'status' => 'will_pickup',
            'stock_deducted' => true,
            'price_type' => 'pickup',
            'commission_rate' => 0.10,
        ]);
        $pickupOrder->items()->create([
            'plant_id' => $partialPlant->id,
            'quantity' => 5,
            'delivered_quantity' => 0,
            'stock_deducted_qty' => 5,
            'unit_price' => 200,
            'cost_price' => 60,
        ]);

        // Default pick-up still blocks
        $this->actingAs($user)
            ->patch("/orders/{$pickupOrder->id}/status", [
                'status' => 'delivered',
                'record_delivery' => false,
                'delivery_date' => '2026-11-17',
                'primary_personnel_id' => $handler->id,
                'primary_commission_rate' => 0.10,
            ])
            ->assertSessionHasErrors('sourcing');

        $this->actingAs($user)
            ->patch("/orders/{$pickupOrder->id}/status", [
                'status' => 'delivered',
                'record_delivery' => false,
                'skip_stock_deduction' => true,
                'delivery_date' => '2026-11-17',
                'primary_personnel_id' => $handler->id,
                'primary_commission_rate' => 0.10,
                'secondary_personnel_id' => $helper->id,
                'secondary_commission_rate' => 0.05,
                'sourcing' => [
                    [
                        'plant_id' => $partialPlant->id,
                        'supplier_id' => $supplierA->id,
                        'quantity' => 2,
                        'unit_cost' => 100,
                    ],
                ],
            ])
            ->assertSessionHas('success');

        $pickupOrder->refresh();
        $pickupItem = $pickupOrder->items()->first();

        $this->assertSame('delivered', $pickupOrder->status);
        $this->assertSame(3, $partialPlant->fresh()->stock_quantity); // untouched
        $this->assertSame(0, (int) $pickupItem->stock_deducted_qty);
        // Blended cost: (3*60 + 2*100) / 5 = 380 / 5 = 76.0
        $this->assertEquals(76.0, (float) $pickupItem->cost_price);
        // Revenue: 5*200 = 1000; Cost: 380; Profit: 620 -> Primary 10% = 62.0, Secondary 5% = 31.0
        $this->assertEquals(62.0, (float) $pickupOrder->commission_amount);
        $this->assertEquals(31.0, (float) $pickupOrder->secondary_commission_amount);

        // Reverting pick-up restores 0 stock (shelf stays at 3)
        $this->actingAs($user)
            ->patch("/orders/{$pickupOrder->id}/status", [
                'status' => 'will_pickup',
            ])
            ->assertSessionHas('success');

        $this->assertSame(3, $partialPlant->fresh()->stock_quantity);
        $this->assertEquals(0.0, (float) $pickupOrder->fresh()->commission_amount);
        $this->assertEquals(0.0, (float) $pickupOrder->fresh()->secondary_commission_amount);
    }
}

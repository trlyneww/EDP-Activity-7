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
use App\Services\DeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DeliveryScheduleTest extends TestCase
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

    public function test_location_resolver_maps_bicol_areas_and_municipalities(): void
    {
        $service = app(DeliveryService::class);

        $this->assertSame(
            ['area' => 'Camarines Sur', 'municipality' => 'Naga City', 'is_na' => false],
            $service->resolveLocation('Cam Sur, Naga')
        );
        $this->assertSame(
            ['area' => 'Camarines Sur (Partido)', 'municipality' => 'Goa', 'is_na' => false],
            $service->resolveLocation('Camarines Sur, Goa')
        );
        $this->assertSame(
            ['area' => 'Camarines Sur (Partido)', 'municipality' => 'Partido', 'is_na' => false],
            $service->resolveLocation('Camarines Sur, Partido')
        );
        $this->assertSame(
            ['area' => 'Camarines Sur (Partido)', 'municipality' => 'San Jose', 'is_na' => false],
            $service->resolveLocation('Camarines Sur, San Jose, Brgy. Del Carmen Pob.')
        );
        $this->assertSame(
            ['area' => 'Albay', 'municipality' => 'Malilipot', 'is_na' => false],
            $service->resolveLocation('Albay, Malilipot, San Jose')
        );
        $this->assertSame(
            ['area' => 'Camarines Sur', 'municipality' => 'Nabua', 'is_na' => false],
            $service->resolveLocation('Nabua, San Jose')
        );
        $this->assertSame(
            ['area' => 'Camarines Norte', 'municipality' => 'Santa Elena', 'is_na' => false],
            $service->resolveLocation('Camarines Norte, Santa Elena')
        );
        $this->assertSame(
            ['area' => 'Camarines Norte', 'municipality' => 'Daet', 'is_na' => false],
            $service->resolveLocation('Camarines Sur, Daet')
        );
        $this->assertSame(
            ['area' => 'Catanduanes', 'municipality' => 'Virac', 'is_na' => false],
            $service->resolveLocation('Catanduanes, Virac')
        );
        $this->assertSame(
            ['area' => 'Masbate', 'municipality' => 'Cataingan', 'is_na' => false],
            $service->resolveLocation('Masbate, Cataingan')
        );
        $this->assertSame(
            ['area' => 'Albay', 'municipality' => 'Guinobatan', 'is_na' => false],
            $service->resolveLocation('Albay, Guinobatan, Poblacion')
        );
        $this->assertSame(
            ['area' => 'Sorsogon', 'municipality' => 'Bulan', 'is_na' => false],
            $service->resolveLocation('Sorsogon, Bulan')
        );
        $this->assertSame(
            ['area' => 'Camarines Sur', 'municipality' => 'Iriga City', 'is_na' => false],
            $service->resolveLocation('Iriga')
        );
        $this->assertSame(
            ['area' => 'Camarines Sur', 'municipality' => 'Iriga City', 'is_na' => false],
            $service->resolveLocation('Camarines Sur, Iriga, San Vicente Sur')
        );
        $this->assertSame(
            ['area' => 'Camarines Sur', 'municipality' => 'Iriga City', 'is_na' => false],
            $service->resolveLocation('Camarines Sur, Iriga City')
        );
        $this->assertSame(
            ['area' => 'Camarines Sur', 'municipality' => 'Naga City', 'is_na' => false],
            $service->resolveLocation('Naga, San Felipe')
        );
        $this->assertSame(
            ['area' => 'Camarines Sur', 'municipality' => 'Naga City', 'is_na' => false],
            $service->resolveLocation('Naga, Concepcion Grande, Pepsi Plant')
        );
        $this->assertSame(
            ['area' => 'Albay', 'municipality' => 'Legazpi City', 'is_na' => false],
            $service->resolveLocation('Albay, Legazpi, Old Albay')
        );
        $this->assertSame(
            ['area' => 'Albay', 'municipality' => 'Pio Duran', 'is_na' => false],
            $service->resolveLocation('Albay, Pioduran')
        );
        $this->assertSame(
            ['area' => 'Albay', 'municipality' => 'Guinobatan', 'is_na' => false],
            $service->resolveLocation('Albay, guinobatan')
        );
        $this->assertSame(
            ['area' => 'Camarines Sur (Partido)', 'municipality' => 'Sagñay', 'is_na' => false],
            $service->resolveLocation('Camarines Sur, Sagñay')
        );
        $this->assertSame(
            ['area' => 'Camarines Sur (Partido)', 'municipality' => 'Sagñay', 'is_na' => false],
            $service->resolveLocation('Camarines Sur, SagÃ±ay')
        );
        $this->assertSame(
            ['area' => 'Camarines Norte', 'municipality' => 'Labo', 'is_na' => false],
            $service->resolveLocation('Camarines Sur, Labo Police Station')
        );
        $this->assertSame(
            ['area' => 'Sorsogon', 'municipality' => 'Sorsogon City', 'is_na' => false],
            $service->resolveLocation('Sorsogon, Sorsogon City, Talisay')
        );
        $this->assertSame(
            ['area' => 'Camarines Sur', 'municipality' => 'Canaman', 'is_na' => false],
            $service->resolveLocation('Camarines Sur, Canaman, Baras, Leticia Heights')
        );
        $this->assertSame(
            ['area' => 'Camarines Sur', 'municipality' => 'Sipocot', 'is_na' => false],
            $service->resolveLocation('Camarines Sur, Sipocot / Albay, Ligao')
        );
        $this->assertSame(
            ['area' => 'Camarines Sur', 'municipality' => 'Ocampo / Iriga', 'is_na' => false],
            $service->resolveLocation('Camarines Sur, Ocampo / Iriga')
        );
        $this->assertSame(
            ['area' => 'Other', 'municipality' => 'Unspecified (N/A)', 'is_na' => true],
            $service->resolveLocation('N/A')
        );
    }

    public function test_schedule_complete_backfill_and_delete_delivery_workflow(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Grafted']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Guimaras Mango',
            'price' => 200,
            'cost_price' => 100,
            'stock_quantity' => 12,
        ]);

        $custWait = Customer::create(['first_name' => 'Ana', 'last_name' => 'Cruz', 'address' => 'Albay, Legazpi', 'lead_status' => 'converted']);
        $custFollow = Customer::create(['first_name' => 'Ben', 'last_name' => 'Lim', 'address' => 'Albay, Daraga', 'lead_status' => 'new']);
        $custBackfill = Customer::create(['first_name' => 'Cara', 'last_name' => 'Diaz', 'address' => 'Sorsogon, Bulan', 'lead_status' => 'converted']);
        $handler = Personnel::create([
            'first_name' => 'Blanidel',
            'last_name' => 'Tuazon',
            'role' => 'sales_handler',
            'default_commission_rate' => 0.10,
            'status' => 'active',
        ]);
        $driver = Personnel::create([
            'first_name' => 'Leo',
            'last_name' => 'Tan',
            'role' => 'driver',
            'default_trip_fee' => 1000,
            'status' => 'active',
        ]);

        $waitingOrder = Order::create([
            'customer_id' => $custWait->id,
            'personnel_id' => $handler->id,
            'ordered_at' => 'N/A',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
            'commission_rate' => 0.10,
        ]);
        $waitingOrder->items()->create(['plant_id' => $plant->id, 'quantity' => 8, 'unit_price' => 200, 'cost_price' => 100]);

        $followOrder = Order::create([
            'customer_id' => $custFollow->id,
            'personnel_id' => $handler->id,
            'ordered_at' => '2026-12-01',
            'status' => 'will_order',
            'price_type' => 'retail',
            'commission_rate' => 0.10,
        ]);
        $followOrder->items()->create(['plant_id' => $plant->id, 'quantity' => 4, 'unit_price' => 200, 'cost_price' => 100]);

        $deliveredUnbatched = Order::create([
            'customer_id' => $custBackfill->id,
            'ordered_at' => '2026-10-15',
            'status' => 'delivered',
            'price_type' => 'retail',
            'commission_rate' => 0.10,
            'commission_amount' => 20,
        ]);
        $deliveredUnbatched->items()->create(['plant_id' => $plant->id, 'quantity' => 2, 'unit_price' => 200, 'cost_price' => 100]);

        // 1. Orders page provides planner candidates & active tab flag
        $this->actingAs($user)
            ->get('/orders?tab=deliveries')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Index')
                ->where('activeTab', 'deliveries')
                ->has('deliveryCandidates', 3)
            );

        // 2. Schedule an upcoming Albay delivery (optional driver left null, promotes will_order -> waiting_delivery)
        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-12-10',
                'area' => 'Albay',
                'personnel_id' => null,
                'status' => 'scheduled',
                'notes' => 'Morning highway route',
                'order_ids' => [$waitingOrder->id, $followOrder->id],
            ])
            ->assertRedirect('/orders?tab=deliveries')
            ->assertSessionHas('success');

        $scheduled = Delivery::where('area', 'Albay')->firstOrFail();
        $this->assertSame('scheduled', $scheduled->status);
        $this->assertSame($scheduled->id, $waitingOrder->fresh()->delivery_id);
        $this->assertSame('waiting_delivery', $followOrder->fresh()->status);
        $this->assertEquals(0.0, (float) $waitingOrder->fresh()->commission_amount);

        // Stock must NOT be touched when scheduling (deducted only upon completion)
        $this->assertSame(12, $plant->fresh()->stock_quantity);

        // 3. Complete the scheduled delivery with driver assigned -> preserves Sales Handler on orders, records driver_fee + other_expenses, calculates commission on profit after delivery costs
        $this->actingAs($user)
            ->post("/deliveries/{$scheduled->id}/complete", [
                'personnel_id' => $driver->id,
                'driver_fee' => 500,
                'other_expenses' => 100,
                'delivery_date' => '2026-12-11',
            ])
            ->assertRedirect('/orders?tab=deliveries')
            ->assertSessionHas('success');

        $scheduled->refresh();
        $waitingOrder->refresh();
        $followOrder->refresh();

        $this->assertSame('completed', $scheduled->status);
        $this->assertSame($driver->id, $scheduled->personnel_id);
        $this->assertEquals(500.0, (float) $scheduled->driver_fee);
        $this->assertEquals(100.0, (float) $scheduled->other_expenses);
        // Delivery NEVER overwrites the Sales Handler assigned on orders
        $this->assertSame($handler->id, $waitingOrder->personnel_id);
        $this->assertSame($handler->id, $followOrder->personnel_id);
        $this->assertSame('2026-12-11', $waitingOrder->ordered_at); // N/A backfilled
        $this->assertSame('2026-12-01', $followOrder->ordered_at);  // Already dated preserved
        $this->assertSame('delivered', $waitingOrder->status);
        $this->assertSame('delivered', $followOrder->status);
        // Commissions stay tied strictly to order profit (independent of driver fees and trip expenses):
        // waitingOrder GP = 800 -> 10% = 80.0; followOrder GP = 400 -> 10% = 40.0
        $this->assertEquals(80.0, (float) $waitingOrder->commission_amount);
        $this->assertEquals(40.0, (float) $followOrder->commission_amount);
        // Delivery trip profit excludes order commissions: 1200 GP - 500 driver_fee - 100 other_expenses = 600.0
        $listedTrips = collect(app(DeliveryService::class)->listDeliveries());
        $completedTripData = $listedTrips->firstWhere('id', $scheduled->id);
        $this->assertEquals(600.0, (float) $completedTripData['total_profit']);
        $this->assertArrayNotHasKey('total_commission', $completedTripData);
        // Completing the delivery deducts nursery stock (12 delivered from 12 available -> 0 remaining)
        $this->assertSame(0, $plant->fresh()->stock_quantity);

        // 4. Backfill an unbatched historical delivered order directly as completed
        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-10-15',
                'area' => 'Sorsogon',
                'personnel_id' => null,
                'status' => 'completed',
                'notes' => 'October Sorsogon backfill',
                'order_ids' => [$deliveredUnbatched->id],
            ])
            ->assertRedirect('/orders?tab=deliveries')
            ->assertSessionHas('success');

        $backfill = Delivery::where('area', 'Sorsogon')->firstOrFail();
        $this->assertSame('completed', $backfill->status);
        $this->assertSame($backfill->id, $deliveredUnbatched->fresh()->delivery_id);
        $this->assertEquals(20.0, (float) $deliveredUnbatched->fresh()->commission_amount); // preserved

        // 5. Deleting a delivery schedule unlinks orders without deleting them
        $this->actingAs($user)
            ->delete("/deliveries/{$backfill->id}")
            ->assertRedirect('/orders?tab=deliveries')
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('deliveries', ['id' => $backfill->id]);
        $this->assertNull($deliveredUnbatched->fresh()->delivery_id);
        $this->assertDatabaseHas('orders', ['id' => $deliveredUnbatched->id]);
    }

    public function test_scheduled_delivery_keeps_blank_driver_fee_tbd_until_completed(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
        $class = Classification::create(['name' => 'Trees']);
        $plant = Plant::create(['classification_id' => $class->id, 'name' => 'Calamansi', 'price' => 200, 'cost_price' => 80, 'stock_quantity' => 10]);
        $driver = Personnel::create([
            'first_name' => 'Marco',
            'last_name' => 'Diaz',
            'role' => 'driver',
            'default_trip_fee' => 1000,
            'status' => 'active',
        ]);
        $customer = Customer::create([
            'first_name' => 'Ana',
            'last_name' => 'Reyes',
            'address' => 'Albay, Legazpi',
            'lead_status' => 'converted',
        ]);
        $order = Order::create([
            'customer_id' => $customer->id,
            'ordered_at' => '2026-12-11',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $order->items()->create(['plant_id' => $plant->id, 'quantity' => 2, 'unit_price' => 200, 'cost_price' => 80]);

        // Scheduling with a driver and blank driver_fee leaves driver_fee unsettled (0.0) until completion
        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-12-12',
                'area' => 'Albay',
                'personnel_id' => $driver->id,
                'driver_fee' => null,
                'status' => 'scheduled',
                'order_ids' => [$order->id],
            ])
            ->assertRedirect('/orders?tab=deliveries');

        $trip = Delivery::firstOrFail();
        $this->assertSame('scheduled', $trip->status);
        $this->assertEquals(0.0, (float) $trip->driver_fee);

        // Finalizing the trip records the actual driver fee
        $this->actingAs($user)
            ->post("/deliveries/{$trip->id}/complete", [
                'personnel_id' => $driver->id,
                'driver_fee' => 750,
                'other_expenses' => 0,
                'delivery_date' => '2026-12-12',
            ])
            ->assertRedirect('/orders?tab=deliveries');

        $trip->refresh();
        $this->assertSame('completed', $trip->status);
        $this->assertEquals(750.0, (float) $trip->driver_fee);
    }

    public function test_delivery_revenue_sheet_includes_subquantities_sources_and_totals(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Grafted']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Calamansi Grafted',
            'price' => 200,
            'cost_price' => 80,
            'stock_quantity' => 5,
        ]);
        $supplier = Supplier::create([
            'name' => 'Rhose Lat Nursery',
            'status' => 'active',
        ]);

        $c1 = Customer::create([
            'first_name' => 'Mara',
            'last_name' => 'Luna',
            'address' => 'Albay, Legazpi',
            'lead_status' => 'converted',
        ]);
        $c2 = Customer::create([
            'first_name' => 'Nino',
            'last_name' => 'Pe',
            'address' => 'Albay, Daraga',
            'lead_status' => 'converted',
        ]);

        $order1 = Order::create([
            'customer_id' => $c1->id,
            'ordered_at' => '2026-12-11',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $order1->items()->create([
            'plant_id' => $plant->id,
            'quantity' => 4,
            'unit_price' => 200,
            'cost_price' => 80,
        ]);

        $order2 = Order::create([
            'customer_id' => $c2->id,
            'ordered_at' => '2026-12-11',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $order2->items()->create([
            'plant_id' => $plant->id,
            'quantity' => 4,
            'unit_price' => 200,
            'cost_price' => 80,
        ]);

        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-12-11',
                'area' => 'Albay',
                'status' => 'completed',
                'driver_fee' => 300,
                'other_expenses' => 50,
                'order_ids' => [$order1->id, $order2->id],
                'sourcing' => [
                    [
                        'plant_id' => $plant->id,
                        'supplier_id' => $supplier->id,
                        'quantity' => 3,
                        'unit_cost' => 120,
                    ],
                ],
            ])
            ->assertRedirect('/orders?tab=deliveries');

        $trips = app(DeliveryService::class)->listDeliveries();
        $this->assertCount(1, $trips);

        $trip = $trips[0];
        $this->assertCount(2, $trip['revenue_sheet']);

        $ownRow = collect($trip['revenue_sheet'])->firstWhere('is_own', true);
        $supRow = collect($trip['revenue_sheet'])->firstWhere('is_own', false);

        $this->assertNotNull($ownRow);
        $this->assertSame(5, $ownRow['qty']);
        $this->assertSame([4, 1], $ownRow['subquantities']);
        $this->assertSame('4 + 1', $ownRow['subquantity_label']);
        $this->assertEquals(80.0, $ownRow['unit_cost']);
        $this->assertEquals(400.0, $ownRow['total_cost']);
        $this->assertEquals(1000.0, $ownRow['revenue']);
        $this->assertEquals(600.0, $ownRow['sub_profit']);

        $this->assertNotNull($supRow);
        $this->assertSame('Rhose Lat Nursery', $supRow['source_name']);
        $this->assertSame(3, $supRow['qty']);
        $this->assertSame([3], $supRow['subquantities']);
        $this->assertSame('3', $supRow['subquantity_label']);
        $this->assertEquals(120.0, $supRow['unit_cost']);
        $this->assertEquals(360.0, $supRow['total_cost']);
        $this->assertEquals(600.0, $supRow['revenue']);
        $this->assertEquals(240.0, $supRow['sub_profit']);

        $this->assertSame([
            'total_qty' => 8,
            'total_capital' => 760.0,
            'total_sales' => 1600.0,
            'total_subprofit' => 840.0,
            'total_order_discounts' => 0.0,
            'total_shipping_fees' => 0.0,
        ], $trip['revenue_sheet_totals']);

        $this->assertEquals(490.0, $trip['total_profit']);

        $this->actingAs($user)
            ->get('/orders?tab=deliveries')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Index')
                ->has('deliveries.0.revenue_sheet', 2)
                ->where('deliveries.0.revenue_sheet_totals.total_sales', 1600)
                ->where('deliveries.0.revenue_sheet_totals.total_subprofit', 840)
            );
    }

    public function test_delivery_planner_and_location_resolver_handle_gubat_reversed_addresses_and_custom_trip_area(): void
    {
        $service = app(DeliveryService::class);

        $this->assertSame(
            ['area' => 'Sorsogon', 'municipality' => 'Gubat', 'is_na' => false],
            $service->resolveLocation('Gubat, Sorsogon')
        );
        $this->assertSame(
            ['area' => 'Sorsogon', 'municipality' => 'Gubat', 'is_na' => false],
            $service->resolveLocation('Sorsogon, Gubat ,naagtan purok2')
        );
        $this->assertSame(
            ['area' => 'Sorsogon', 'municipality' => 'Gubat', 'is_na' => false],
            $service->resolveLocation('Gubat, Naagtan')
        );
        $this->assertSame(
            ['area' => 'Albay', 'municipality' => 'Santo Domingo', 'is_na' => false],
            $service->resolveLocation('Albay, Sto. Domingo')
        );
        $this->assertSame(
            ['area' => 'Sorsogon', 'municipality' => 'Santa Magdalena', 'is_na' => false],
            $service->resolveLocation('Sorsogon, Sta. Magdalena')
        );
        $this->assertSame(
            ['area' => 'Catanduanes', 'municipality' => 'Pandan', 'is_na' => false],
            $service->resolveLocation('Catanduanes, Pandan')
        );
        $this->assertSame(
            ['area' => 'Masbate', 'municipality' => 'Aroroy', 'is_na' => false],
            $service->resolveLocation('Masbate, Aroroy')
        );

        $user = $this->createUser();
        $class = Classification::create(['name' => 'Trees']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Pili',
            'price' => 250,
            'cost_price' => 100,
            'stock_quantity' => 10,
        ]);
        $customer = Customer::create([
            'first_name' => 'Joybel',
            'last_name' => 'Bugna',
            'address' => 'Gubat, Sorsogon',
            'lead_status' => 'converted',
        ]);
        $order = Order::create([
            'customer_id' => $customer->id,
            'ordered_at' => '2026-12-11',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $order->items()->create(['plant_id' => $plant->id, 'quantity' => 2, 'unit_price' => 250, 'cost_price' => 100]);

        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-12-12',
                'area' => 'Sorsogon — Gubat',
                'status' => 'scheduled',
                'order_ids' => [$order->id],
            ])
            ->assertRedirect('/orders?tab=deliveries')
            ->assertSessionHas('success');

        $trip = Delivery::firstOrFail();
        $this->assertSame('Sorsogon — Gubat', $trip->area);
    }
}

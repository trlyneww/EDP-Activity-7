<?php

namespace Tests\Feature;

use App\Models\Classification;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\DeliverySourcingItem;
use App\Models\ExportHistory;
use App\Models\InventoryStockLot;
use App\Models\Order;
use App\Models\Personnel;
use App\Models\Plant;
use App\Models\Supplier;
use App\Models\User;
use App\Services\DeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DeliveryMultiSupplierAndRevenueSheetTest extends TestCase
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

    public function test_one_plant_split_across_own_stock_and_multiple_suppliers_tracks_stock_revenue_sheet_reports_and_csv(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Grafted']);

        $mango = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Guimaras Mango',
            'price' => 200,
            'cost_price' => 80,
            'stock_quantity' => 5,
        ]);

        $lot = InventoryStockLot::create([
            'plant_id' => $mango->id,
            'initial_qty' => 5,
            'remaining_qty' => 5,
            'unit_cost' => 80,
            'received_at' => '2026-12-01',
        ]);

        $supplierA = Supplier::create(['name' => 'Supplier A', 'status' => 'active']);
        $supplierB = Supplier::create(['name' => 'Supplier B', 'status' => 'active']);

        $customer = Customer::create([
            'first_name' => 'Marco',
            'last_name' => 'Reyes',
            'address' => 'Albay, Legazpi',
            'lead_status' => 'converted',
        ]);

        $driver = Personnel::create([
            'first_name' => 'Leo',
            'last_name' => 'Tan',
            'role' => 'driver',
            'default_trip_fee' => 300,
            'status' => 'active',
        ]);

        // Order needs 10 Guimaras Mango -> 2 Own Stock (@ 80) + 3 Supplier A (@ 110) + 5 Supplier B (@ 120)
        $order = Order::create([
            'customer_id' => $customer->id,
            'ordered_at' => '2026-12-09',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $item = $order->items()->create([
            'plant_id' => $mango->id,
            'quantity' => 10,
            'delivered_quantity' => 0,
            'unit_price' => 200,
            'cost_price' => 80,
        ]);

        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-12-09',
                'area' => 'Albay',
                'personnel_id' => $driver->id,
                'driver_fee' => 300,
                'other_expenses' => 0,
                'status' => 'completed',
                'order_ids' => [$order->id],
                'sourcing' => [
                    [
                        'plant_id' => $mango->id,
                        'supplier_id' => $supplierA->id,
                        'quantity' => 3,
                        'unit_cost' => 110,
                    ],
                    [
                        'plant_id' => $mango->id,
                        'supplier_id' => $supplierB->id,
                        'quantity' => 5,
                        'unit_cost' => 120,
                    ],
                ],
            ])
            ->assertRedirect('/orders?tab=deliveries');

        $trip = Delivery::firstOrFail();

        // Only 2 own nursery plants deducted from stock & FIFO lot
        $this->assertSame(3, $mango->fresh()->stock_quantity);
        $this->assertSame(3, $lot->fresh()->remaining_qty);

        // Two sourcing items recorded for the same plant
        $this->assertSame(2, DeliverySourcingItem::where('delivery_id', $trip->id)->where('plant_id', $mango->id)->count());

        // Weighted average blended unit cost = (2*80 + 3*110 + 5*120) / 10 = 109.00
        $this->assertEquals(109.0, (float) $item->fresh()->cost_price);

        // Delivery listing includes multi-supplier sources & Revenue Sheet broken down by Source
        $listed = app(DeliveryService::class)->listDeliveries()[0];
        $this->assertCount(2, $listed['load_sheet'][0]['sources']);
        $this->assertSame(8, $listed['load_sheet'][0]['sourced_qty']);

        $sheet = collect($listed['revenue_sheet']);
        $this->assertCount(3, $sheet);

        $ownRow = $sheet->firstWhere('source_name', 'Own Nursery');
        $rowA = $sheet->firstWhere('source_name', 'Supplier A');
        $rowB = $sheet->firstWhere('source_name', 'Supplier B');

        $this->assertNotNull($ownRow);
        $this->assertSame(2, $ownRow['qty']);
        $this->assertEquals(400.0, (float) $ownRow['revenue']);
        $this->assertEquals(160.0, (float) $ownRow['total_cost']);
        $this->assertEquals(240.0, (float) $ownRow['sub_profit']);

        $this->assertNotNull($rowA);
        $this->assertSame(3, $rowA['qty']);
        $this->assertEquals(600.0, (float) $rowA['revenue']);
        $this->assertEquals(330.0, (float) $rowA['total_cost']);
        $this->assertEquals(270.0, (float) $rowA['sub_profit']);

        $this->assertNotNull($rowB);
        $this->assertSame(5, $rowB['qty']);
        $this->assertEquals(1000.0, (float) $rowB['revenue']);
        $this->assertEquals(600.0, (float) $rowB['total_cost']);
        $this->assertEquals(400.0, (float) $rowB['sub_profit']);

        $subtotals = collect($listed['source_subtotals']);
        $this->assertCount(3, $subtotals);
        $this->assertEquals(2000.0, (float) $subtotals->sum('revenue'));
        $this->assertEquals(910.0, (float) $subtotals->sum('sub_profit'));

        // Reports Delivery tab provides bySource and plantRevenueBySource
        $this->actingAs($user)
            ->get('/reports?tab=deliveries&date_from=2026-12-09&date_to=2026-12-09')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('deliveryAnalytics.bySource', 3)
                ->where('deliveryAnalytics.bySource.0.source_name', 'Own Nursery')
                ->where('deliveryAnalytics.bySource.0.plants_count', 2)
                ->where('deliveryAnalytics.bySource.1.source_name', 'Supplier B')
                ->where('deliveryAnalytics.bySource.1.plants_count', 5)
                ->where('deliveryAnalytics.bySource.2.source_name', 'Supplier A')
                ->where('deliveryAnalytics.bySource.2.plants_count', 3)
                ->has('deliveryAnalytics.plantRevenueBySource', 3)
            );

        // Exporting Delivery Revenue Sheet CSV saves a complete spreadsheet with source rows
        $this->actingAs($user)
            ->post('/reports/export', [
                'report_type' => 'Delivery Revenue Sheet',
                'date_from' => '2026-12-09',
                'date_to' => '2026-12-09',
            ])
            ->assertSessionHas('success');

        $export = ExportHistory::where('report_type', 'Delivery Revenue Sheet')->latest('id')->firstOrFail();
        $this->assertStringContainsString('Guimaras Mango', $export->file_data);
        $this->assertStringContainsString('Own Nursery', $export->file_data);
        $this->assertStringContainsString('Supplier A', $export->file_data);
        $this->assertStringContainsString('Supplier B', $export->file_data);
    }

    public function test_multi_supplier_total_cannot_exceed_needed_quantity(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Grafted']);
        $plant = Plant::create(['classification_id' => $class->id, 'name' => 'Santol', 'price' => 150, 'cost_price' => 60, 'stock_quantity' => 5]);
        $supplierA = Supplier::create(['name' => 'Supplier A', 'status' => 'active']);
        $supplierB = Supplier::create(['name' => 'Supplier B', 'status' => 'active']);
        $customer = Customer::create(['first_name' => 'Ana', 'last_name' => 'Cruz', 'address' => 'Albay, Daraga', 'lead_status' => 'converted']);

        $order = Order::create([
            'customer_id' => $customer->id,
            'ordered_at' => '2026-12-09',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $order->items()->create(['plant_id' => $plant->id, 'quantity' => 10, 'delivered_quantity' => 0, 'unit_price' => 150, 'cost_price' => 60]);

        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-12-09',
                'area' => 'Albay',
                'status' => 'scheduled',
                'order_ids' => [$order->id],
                'sourcing' => [
                    ['plant_id' => $plant->id, 'supplier_id' => $supplierA->id, 'quantity' => 4, 'unit_cost' => 80],
                    ['plant_id' => $plant->id, 'supplier_id' => $supplierB->id, 'quantity' => 7, 'unit_cost' => 90],
                ],
            ])
            ->assertSessionHasErrors('sourcing');

        $this->assertSame(0, Delivery::count());
    }

    public function test_revenue_sheet_caps_sourcing_cleanly_when_paired_with_partial_delivery(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Grafted']);
        $plant = Plant::create(['classification_id' => $class->id, 'name' => 'Rambutan', 'price' => 180, 'cost_price' => 70, 'stock_quantity' => 10]);
        $supplierA = Supplier::create(['name' => 'Supplier A', 'status' => 'active']);
        $supplierB = Supplier::create(['name' => 'Supplier B', 'status' => 'active']);
        $customer = Customer::create(['first_name' => 'Ben', 'last_name' => 'Lim', 'address' => 'Albay, Tabaco', 'lead_status' => 'converted']);

        $order = Order::create([
            'customer_id' => $customer->id,
            'ordered_at' => '2026-12-09',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $item = $order->items()->create(['plant_id' => $plant->id, 'quantity' => 10, 'delivered_quantity' => 0, 'unit_price' => 180, 'cost_price' => 70]);

        // Scheduled trip sourcing planned 3 A + 4 B; at completion 4 forgotten (only 6 delivered)
        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-12-09',
                'area' => 'Albay',
                'status' => 'completed',
                'order_ids' => [$order->id],
                'delivered_items' => [
                    ['order_item_id' => $item->id, 'quantity' => 6],
                ],
                'sourcing' => [
                    ['plant_id' => $plant->id, 'supplier_id' => $supplierA->id, 'quantity' => 3, 'unit_cost' => 90],
                    ['plant_id' => $plant->id, 'supplier_id' => $supplierB->id, 'quantity' => 4, 'unit_cost' => 100],
                ],
            ])
            ->assertRedirect('/orders?tab=deliveries');

        $listed = app(DeliveryService::class)->listDeliveries()[0];
        $sheet = collect($listed['revenue_sheet']);

        // Delivered qty is 6 -> Supplier A takes 3 (270 cost) and Supplier B is capped at 3 (300 cost)
        $this->assertSame(6, (int) $sheet->sum('qty'));
        $this->assertEquals(1080.0, (float) $sheet->sum('revenue'));
        $this->assertEquals(570.0, (float) $sheet->sum('total_cost'));
        $this->assertEquals(510.0, (float) $sheet->sum('sub_profit'));
    }
}

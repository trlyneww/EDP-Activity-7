<?php

namespace Tests\Feature;

use App\Models\Classification;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\InventoryStockLot;
use App\Models\Order;
use App\Models\OrderItemLotAllocation;
use App\Models\Personnel;
use App\Models\Plant;
use App\Models\Supplier;
use App\Models\SupplierCatalogItem;
use App\Models\SupplierPlantPrice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class FifoAndSupplierCatalogTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdmin(): User
    {
        return User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
    }

    public function test_import_rhose_lat_command_aligns_matched_and_unlisted_without_overwriting_costs(): void
    {
        $cat = Classification::create(['name' => 'Grafted']);
        $mango = Plant::create(['classification_id' => $cat->id, 'name' => 'Guimaras Mango', 'price' => 200, 'cost_price' => 95, 'stock_quantity' => 5]);
        $atis = Plant::create(['classification_id' => $cat->id, 'name' => 'Atis', 'price' => 200, 'cost_price' => 130, 'stock_quantity' => 0]);
        $calXL = Plant::create(['classification_id' => $cat->id, 'name' => 'Calamansi XL Fruiting', 'price' => 200, 'cost_price' => 80, 'stock_quantity' => 0]);

        $this->artisan('rootstock:import-rhose-lat')->assertExitCode(0);

        $supplier = Supplier::where('name', 'Rhose Lat')->firstOrFail();
        $this->assertSame('Batangas', $supplier->location);

        // Matched prices imported
        $this->assertDatabaseHas('supplier_plant_prices', ['supplier_id' => $supplier->id, 'plant_id' => $mango->id, 'unit_price' => 75]);
        $this->assertDatabaseHas('supplier_plant_prices', ['supplier_id' => $supplier->id, 'plant_id' => $atis->id, 'unit_price' => 45]);
        $this->assertDatabaseHas('supplier_plant_prices', ['supplier_id' => $supplier->id, 'plant_id' => $calXL->id, 'unit_price' => 75]);

        // Unlisted & extra size catalog imported (56 entries)
        $this->assertSame(56, SupplierCatalogItem::where('supplier_id', $supplier->id)->whereNull('plant_id')->count());
        $this->assertDatabaseHas('supplier_catalog_items', [
            'supplier_id' => $supplier->id,
            'name' => 'Chocanan Mango',
            'size' => 'Medium',
            'unit_price' => 75,
        ]);

        // Existing plant cost_price must NOT be overwritten
        $this->assertEquals(95.0, (float) $mango->fresh()->cost_price);
        $this->assertEquals(130.0, (float) $atis->fresh()->cost_price);
    }

    public function test_import_ate_bb_command_uses_previous_cost_when_present_and_current_cost_otherwise(): void
    {
        $cat = Classification::create(['name' => 'Grafted']);
        $santol = Plant::create([
            'classification_id' => $cat->id,
            'name' => 'Bangkok Santol',
            'price' => 250,
            'cost_price' => 60,
            'previous_cost_price' => 180,
            'stock_quantity' => 4,
        ]);
        $lemon = Plant::create([
            'classification_id' => $cat->id,
            'name' => 'American Lemon',
            'price' => 200,
            'cost_price' => 120,
            'previous_cost_price' => null,
            'stock_quantity' => 0,
        ]);
        $unpriced = Plant::create([
            'classification_id' => $cat->id,
            'name' => 'Unpriced Variety',
            'price' => 100,
            'cost_price' => null,
            'previous_cost_price' => null,
            'stock_quantity' => 0,
        ]);

        $this->artisan('rootstock:import-ate-bb')->assertExitCode(0);

        $supplier = Supplier::where('name', 'Ate BB')->firstOrFail();
        $this->assertSame('active', $supplier->status);

        $this->assertDatabaseHas('supplier_plant_prices', [
            'supplier_id' => $supplier->id,
            'plant_id' => $santol->id,
            'unit_price' => 180,
        ]);
        $this->assertDatabaseHas('supplier_plant_prices', [
            'supplier_id' => $supplier->id,
            'plant_id' => $lemon->id,
            'unit_price' => 120,
        ]);
        $this->assertDatabaseMissing('supplier_plant_prices', [
            'supplier_id' => $supplier->id,
            'plant_id' => $unpriced->id,
        ]);

        // Existing plant cost fields must remain untouched.
        $this->assertEquals(60.0, (float) $santol->fresh()->cost_price);
        $this->assertEquals(180.0, (float) $santol->fresh()->previous_cost_price);

        // Idempotent when re-run.
        $this->artisan('rootstock:import-ate-bb')->assertExitCode(0);
        $this->assertSame(1, Supplier::where('name', 'Ate BB')->count());
        $this->assertSame(2, SupplierPlantPrice::count());
    }

    public function test_fifo_lots_consume_oldest_first_calculate_exact_profit_and_restore_on_undo(): void
    {
        $user = $this->makeAdmin();
        $cat = Classification::create(['name' => 'Grafted']);
        $mango = Plant::create([
            'classification_id' => $cat->id,
            'name' => 'Guimaras Mango',
            'price' => 200,
            'cost_price' => 75,
            'stock_quantity' => 5,
            'last_restocked_at' => '2026-12-01 09:00:00',
        ]);

        $supplierB = Supplier::create(['name' => 'Supplier B', 'status' => 'active']);
        $customer = Customer::create(['first_name' => 'Ana', 'last_name' => 'Cruz', 'lead_status' => 'converted']);
        $staff = Personnel::create(['first_name' => 'Leo', 'last_name' => 'Tan', 'status' => 'active']);

        // Restock 10 @ 90 from Supplier B (creates Lot A Opening=5@75 and Lot B Restock=10@90)
        $this->actingAs($user)->post('/inventory/restocks/bulk', [
            'restocked_at' => '2026-12-08',
            'supplier_id' => $supplierB->id,
            'stock_applied' => true,
            'update_supplier_prices' => true,
            'items' => [['plant_id' => $mango->id, 'quantity' => 10, 'unit_cost' => 90]],
        ])->assertRedirect('/inventory?tab=restocks');

        $this->assertSame(15, $mango->fresh()->stock_quantity);
        $lots = InventoryStockLot::where('plant_id', $mango->id)->orderBy('received_at')->orderBy('id')->get();
        $this->assertCount(2, $lots);
        $lotA = $lots[0];
        $lotB = $lots[1];
        $this->assertSame(5, $lotA->remaining_qty);
        $this->assertEquals(75.0, (float) $lotA->unit_cost);
        $this->assertSame(10, $lotB->remaining_qty);
        $this->assertEquals(90.0, (float) $lotB->unit_cost);

        // Place pending order for 8 units (leaves both lots intact)
        $this->actingAs($user)->post('/orders', [
            'customer_id' => $customer->id,
            'personnel_id' => $staff->id,
            'ordered_at' => '2026-12-08',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
            'commission_rate' => 0.10,
            'items' => [['plant_id' => $mango->id, 'quantity' => 8]],
        ])->assertSessionHas('success');

        $order = Order::with('items')->firstOrFail();
        $this->assertSame(15, $mango->fresh()->stock_quantity);

        // Deliver order -> consumes 5 @ 75 (=375) + 3 @ 90 (=270) = 645 total cost -> 80.63/unit
        $this->actingAs($user)
            ->patch("/orders/{$order->id}/status", ['status' => 'delivered'])
            ->assertSessionHas('success');

        $order->refresh()->load('items.lotAllocations');
        $item = $order->items->first();
        $this->assertSame(7, $mango->fresh()->stock_quantity);
        $this->assertSame(0, $lotA->fresh()->remaining_qty);
        $this->assertSame(7, $lotB->fresh()->remaining_qty);
        $this->assertEquals(80.63, (float) $item->cost_price);
        $this->assertCount(2, $item->lotAllocations);
        // Net total = 8 * 200 = 1600; FIFO cost = 645; profit = 955; 10% comm = 95.50
        $this->assertEquals(95.5, (float) $order->commission_amount);

        // Revert status back to waiting_delivery -> restores exact 5 to Lot A and 3 to Lot B!
        $this->actingAs($user)
            ->patch("/orders/{$order->id}/status", ['status' => 'waiting_delivery'])
            ->assertSessionHas('success');

        $this->assertSame(15, $mango->fresh()->stock_quantity);
        $this->assertSame(5, $lotA->fresh()->remaining_qty);
        $this->assertSame(10, $lotB->fresh()->remaining_qty);
        $this->assertSame(0, OrderItemLotAllocation::count());

        // Deliver again, then delete -> also restores exact lots cleanly
        $this->actingAs($user)->patch("/orders/{$order->id}/status", ['status' => 'delivered']);
        $this->assertSame(7, $mango->fresh()->stock_quantity);

        $this->actingAs($user)->delete("/orders/{$order->id}")->assertSessionHas('success');
        $this->assertSame(15, $mango->fresh()->stock_quantity);
        $this->assertSame(5, $lotA->fresh()->remaining_qty);
        $this->assertSame(10, $lotB->fresh()->remaining_qty);
    }

    public function test_delivery_blends_fifo_own_lots_with_external_supplier_sourcing(): void
    {
        $user = $this->makeAdmin();
        $cat = Classification::create(['name' => 'Grafted']);
        $mango = Plant::create([
            'classification_id' => $cat->id,
            'name' => 'Guimaras Mango',
            'price' => 250,
            'cost_price' => 75,
            'stock_quantity' => 2,
            'last_restocked_at' => '2026-12-01 09:00:00',
        ]);

        $supplierExt = Supplier::create(['name' => 'Partner Nursery', 'status' => 'active']);
        $customer = Customer::create(['first_name' => 'Ben', 'last_name' => 'Lim', 'address' => 'Albay, Legazpi', 'lead_status' => 'converted']);
        $handler = Personnel::create(['first_name' => 'Blay', 'last_name' => 'Tuazon', 'role' => 'sales_handler', 'default_commission_rate' => 0.10, 'status' => 'active']);
        $driver = Personnel::create(['first_name' => 'Marco', 'last_name' => 'Diaz', 'role' => 'driver', 'default_trip_fee' => 1000, 'status' => 'active']);

        // Order needs 5 (own lot has 2 @ 75, remaining 3 sourced externally @ 120)
        $order = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $handler->id,
            'ordered_at' => '2026-12-08',
            'status' => 'waiting_delivery',
            'stock_deducted' => false,
            'price_type' => 'retail',
            'commission_rate' => 0.10,
        ]);
        $order->items()->create(['plant_id' => $mango->id, 'quantity' => 5, 'unit_price' => 250, 'cost_price' => 75]);

        $this->actingAs($user)->post('/deliveries', [
            'delivery_date' => '2026-12-10',
            'area' => 'Albay',
            'personnel_id' => $driver->id,
            'driver_fee' => 0,
            'other_expenses' => 0,
            'status' => 'completed',
            'order_ids' => [$order->id],
            'sourcing' => [
                ['plant_id' => $mango->id, 'supplier_id' => $supplierExt->id, 'quantity' => 3, 'unit_cost' => 120],
            ],
        ])->assertRedirect('/orders?tab=deliveries');

        $this->assertSame(0, $mango->fresh()->stock_quantity);
        $order->refresh()->load('items');
        // Own FIFO 2 * 75 = 150 + External 3 * 120 = 360 -> total cost = 510 -> blended = 102.00/unit
        $this->assertEquals(102.0, (float) $order->items->first()->cost_price);
        // Revenue = 5 * 250 = 1250; Profit = 1250 - 510 = 740; 10% comm = 74.00
        $this->assertEquals(74.0, (float) $order->commission_amount);
    }

    public function test_supplier_catalog_item_crud_and_promotion_into_inventory(): void
    {
        $user = $this->makeAdmin();
        $cat = Classification::create(['name' => 'Grafted']);
        $supplier = Supplier::create(['name' => 'Rhose Lat', 'location' => 'Batangas', 'status' => 'active']);

        // Add custom catalog entry
        $this->actingAs($user)
            ->post("/suppliers/{$supplier->id}/catalog-items", [
                'name' => 'Chocanan Mango',
                'size' => 'Medium',
                'unit_price' => 75,
            ])
            ->assertSessionHas('success');

        $catalogItem = SupplierCatalogItem::firstOrFail();

        // Inventory page includes unlisted catalog suggestion
        $this->actingAs($user)
            ->get('/inventory?tab=restocks')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->has('supplierCatalogSuggestions', 1)
                ->where('supplierCatalogSuggestions.0.name', 'Chocanan Mango')
                ->where('supplierCatalogSuggestions.0.suggested_plant_name', 'Chocanan Mango')
            );

        // Promote into inventory via store plant
        $this->actingAs($user)
            ->post('/inventory', [
                'classification_id' => $cat->id,
                'name' => 'Chocanan Mango',
                'price' => 220,
                'cost_price' => 75,
                'stock_quantity' => 0,
                'supplier_catalog_item_id' => $catalogItem->id,
                'redirect_tab' => 'restocks',
            ])
            ->assertRedirect('/inventory?tab=restocks');

        $plant = Plant::where('name', 'Chocanan Mango')->firstOrFail();
        $this->assertSame($plant->id, $catalogItem->fresh()->plant_id);
        $this->assertDatabaseHas('supplier_plant_prices', [
            'supplier_id' => $supplier->id,
            'plant_id' => $plant->id,
            'unit_price' => 75,
        ]);

        // Unlisted suggestion no longer appears once promoted
        $this->actingAs($user)
            ->get('/inventory?tab=restocks')
            ->assertInertia(fn (Assert $page) => $page->has('supplierCatalogSuggestions', 0));

        // Can add and delete another catalog item
        $this->actingAs($user)->post("/suppliers/{$supplier->id}/catalog-items", [
            'name' => 'Kaffir',
            'size' => 'XL',
            'unit_price' => 90,
        ]);
        $extra = SupplierCatalogItem::where('name', 'Kaffir')->firstOrFail();
        $this->actingAs($user)
            ->delete("/suppliers/{$supplier->id}/catalog-items/{$extra->id}")
            ->assertSessionHas('success');
        $this->assertDatabaseMissing('supplier_catalog_items', ['id' => $extra->id]);
    }
}

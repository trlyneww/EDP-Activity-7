<?php

namespace Tests\Feature;

use App\Models\Classification;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\Personnel;
use App\Models\Plant;
use App\Models\Supplier;
use App\Models\SupplierPlantPrice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SupplierSystemTest extends TestCase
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

    public function test_supplier_crud_inline_pricelist_sync_and_delete_guard(): void
    {
        $user = $this->makeAdmin();
        $fruit = Classification::create(['name' => 'Fruit']);
        $mango = Plant::create(['classification_id' => $fruit->id, 'name' => 'Mango', 'price' => 250, 'cost_price' => 100, 'stock_quantity' => 5]);
        $lime = Plant::create(['classification_id' => $fruit->id, 'name' => 'Lime', 'price' => 120, 'cost_price' => 40, 'stock_quantity' => 5]);

        // Create supplier
        $this->actingAs($user)
            ->post('/suppliers', [
                'name' => 'Laguna Growers',
                'contact_no' => '09171234567',
                'location' => 'Bay, Laguna',
                'status' => 'active',
                'notes' => 'Primary fruit seedling partner',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $supplier = Supplier::where('name', 'Laguna Growers')->firstOrFail();

        // Sync inline pricelist (set Mango = 95, leave Lime blank, set both then clear Lime)
        $this->actingAs($user)
            ->put("/suppliers/{$supplier->id}/pricelist", [
                'prices' => [
                    ['plant_id' => $mango->id, 'unit_price' => 95],
                    ['plant_id' => $lime->id, 'unit_price' => 35],
                ],
            ])
            ->assertSessionHas('success');

        $this->assertDatabaseHas('supplier_plant_prices', ['supplier_id' => $supplier->id, 'plant_id' => $mango->id, 'unit_price' => 95]);
        $this->assertDatabaseHas('supplier_plant_prices', ['supplier_id' => $supplier->id, 'plant_id' => $lime->id, 'unit_price' => 35]);

        // Clear Lime price
        $this->actingAs($user)
            ->put("/suppliers/{$supplier->id}/pricelist", [
                'prices' => [
                    ['plant_id' => $lime->id, 'unit_price' => null],
                ],
            ])
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('supplier_plant_prices', ['supplier_id' => $supplier->id, 'plant_id' => $lime->id]);

        // Toggle status
        $this->actingAs($user)
            ->patch("/suppliers/{$supplier->id}/status", ['status' => 'inactive'])
            ->assertSessionHas('success');
        $this->assertSame('inactive', $supplier->fresh()->status);

        // Supplier with no history CAN be deleted
        $this->actingAs($user)
            ->delete("/suppliers/{$supplier->id}")
            ->assertRedirect('/suppliers')
            ->assertSessionHas('success');
        $this->assertDatabaseMissing('suppliers', ['id' => $supplier->id]);
    }

    public function test_bulk_restock_uses_and_updates_supplier_pricelist_unless_history_only(): void
    {
        $user = $this->makeAdmin();
        $fruit = Classification::create(['name' => 'Fruit']);
        $mango = Plant::create(['classification_id' => $fruit->id, 'name' => 'Mango', 'price' => 250, 'cost_price' => 100, 'stock_quantity' => 4]);
        $supplier = Supplier::create(['name' => 'Batangas Nursery', 'status' => 'active']);
        SupplierPlantPrice::create(['supplier_id' => $supplier->id, 'plant_id' => $mango->id, 'unit_price' => 88]);

        // Restock using saved supplier price (unit_cost omitted -> falls back to supplier pricelist 88)
        $this->actingAs($user)
            ->post('/inventory/restocks/bulk', [
                'restocked_at' => now()->toDateString(),
                'supplier_id' => $supplier->id,
                'stock_applied' => true,
                'update_supplier_prices' => true,
                'items' => [
                    ['plant_id' => $mango->id, 'quantity' => 5, 'unit_cost' => null],
                ],
            ])
            ->assertRedirect('/inventory?tab=restocks')
            ->assertSessionHas('success');

        $mango->refresh();
        $this->assertSame(9, $mango->stock_quantity);
        $this->assertDatabaseHas('restock_items', ['plant_id' => $mango->id, 'unit_cost' => 88, 'line_total' => 440]);

        // Restock with edited unit_cost = 92 updates supplier pricelist AND plant cost
        $this->actingAs($user)
            ->post('/inventory/restocks/bulk', [
                'restocked_at' => now()->toDateString(),
                'supplier_id' => $supplier->id,
                'stock_applied' => true,
                'update_supplier_prices' => true,
                'items' => [
                    ['plant_id' => $mango->id, 'quantity' => 2, 'unit_cost' => 92],
                ],
            ])
            ->assertRedirect('/inventory?tab=restocks');

        $this->assertEquals(92.0, (float) $mango->fresh()->cost_price);
        $this->assertDatabaseHas('supplier_plant_prices', ['supplier_id' => $supplier->id, 'plant_id' => $mango->id, 'unit_price' => 92]);

        // Past history-only restock must NOT overwrite current supplier price or plant cost
        $this->actingAs($user)
            ->post('/inventory/restocks/bulk', [
                'restocked_at' => '2026-09-01',
                'supplier_id' => $supplier->id,
                'stock_applied' => false,
                'update_supplier_prices' => true,
                'items' => [
                    ['plant_id' => $mango->id, 'quantity' => 10, 'unit_cost' => 60],
                ],
            ])
            ->assertRedirect('/inventory?tab=restocks');

        $this->assertSame(11, $mango->fresh()->stock_quantity);
        $this->assertEquals(92.0, (float) $mango->fresh()->cost_price);
        $this->assertDatabaseHas('supplier_plant_prices', ['supplier_id' => $supplier->id, 'plant_id' => $mango->id, 'unit_price' => 92]);

        // Delete guard: supplier referenced by restock cannot be deleted
        $this->actingAs($user)
            ->delete("/suppliers/{$supplier->id}")
            ->assertSessionHas('error');
        $this->assertDatabaseHas('suppliers', ['id' => $supplier->id]);
    }

    public function test_pre_delivery_sourcing_blends_costs_deducts_only_own_stock_and_records_supplier_history(): void
    {
        $user = $this->makeAdmin();
        $cat = Classification::create(['name' => 'Trees']);
        $mango = Plant::create(['classification_id' => $cat->id, 'name' => 'Mango', 'price' => 250, 'cost_price' => 100, 'stock_quantity' => 2]);
        $cacao = Plant::create(['classification_id' => $cat->id, 'name' => 'Cacao', 'price' => 300, 'cost_price' => 120, 'stock_quantity' => 0]);

        $supplierA = Supplier::create(['name' => 'Supplier Alpha', 'status' => 'active']);
        $supplierB = Supplier::create(['name' => 'Supplier Beta', 'status' => 'active']);
        SupplierPlantPrice::create(['supplier_id' => $supplierA->id, 'plant_id' => $mango->id, 'unit_price' => 140]);
        SupplierPlantPrice::create(['supplier_id' => $supplierB->id, 'plant_id' => $cacao->id, 'unit_price' => 150]);

        $customer = Customer::create(['first_name' => 'Elena', 'last_name' => 'Reyes', 'address' => 'Albay, Legazpi', 'lead_status' => 'converted']);
        $handler = Personnel::create(['first_name' => 'Blay', 'last_name' => 'Tuazon', 'role' => 'sales_handler', 'default_commission_rate' => 0.10, 'status' => 'active']);
        $driver = Personnel::create(['first_name' => 'Marco', 'last_name' => 'Diaz', 'role' => 'driver', 'default_trip_fee' => 1000, 'status' => 'active']);

        // Order needs 5 Mango (own stock = 2, short = 3) + 4 Cacao (own stock = 0, short = 4)
        $order = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $handler->id,
            'ordered_at' => '2026-12-08',
            'status' => 'waiting_delivery',
            'stock_deducted' => false,
            'price_type' => 'retail',
            'commission_rate' => 0.10,
        ]);
        $order->items()->create(['plant_id' => $mango->id, 'quantity' => 5, 'unit_price' => 250, 'cost_price' => 100]);
        $order->items()->create(['plant_id' => $cacao->id, 'quantity' => 4, 'unit_price' => 300, 'cost_price' => 120]);

        // Schedule trip without sourcing first, then update sourcing before completion
        $this->actingAs($user)
            ->post('/deliveries', [
                'delivery_date' => '2026-12-10',
                'area' => 'Albay',
                'personnel_id' => $driver->id,
                'status' => 'scheduled',
                'order_ids' => [$order->id],
            ])
            ->assertRedirect('/orders?tab=deliveries');

        $delivery = Delivery::firstOrFail();

        // Update pre-delivery supplier sourcing with 2 different suppliers
        $this->actingAs($user)
            ->put("/deliveries/{$delivery->id}/sourcing", [
                'sourcing' => [
                    ['plant_id' => $mango->id, 'supplier_id' => $supplierA->id, 'quantity' => 3, 'unit_cost' => 140],
                    ['plant_id' => $cacao->id, 'supplier_id' => $supplierB->id, 'quantity' => 4, 'unit_cost' => 150],
                ],
            ])
            ->assertRedirect('/orders?tab=deliveries')
            ->assertSessionHas('success');

        // Still scheduled -> nursery stock untouched
        $this->assertSame(2, $mango->fresh()->stock_quantity);
        $this->assertSame(0, $cacao->fresh()->stock_quantity);

        // Blended cost check: Mango = (2*100 + 3*140) / 5 = 620 / 5 = 124.00; Cacao = 150.00
        $order->refresh()->load('items');
        $mangoItem = $order->items->firstWhere('plant_id', $mango->id);
        $cacaoItem = $order->items->firstWhere('plant_id', $cacao->id);
        $this->assertEquals(124.0, (float) $mangoItem->cost_price);
        $this->assertEquals(150.0, (float) $cacaoItem->cost_price);

        // Mark delivery completed with driver fee 230 -> profit after delivery = 1230 - 230 = 1000; 10% handler comm = 100.00
        $this->actingAs($user)
            ->post("/deliveries/{$delivery->id}/complete", [
                'personnel_id' => $driver->id,
                'driver_fee' => 230,
                'other_expenses' => 0,
                'delivery_date' => '2026-12-10',
            ])
            ->assertRedirect('/orders?tab=deliveries')
            ->assertSessionHas('success');

        // Own stock deducted ONLY for the non-sourced own portion: Mango 2 -> 0, Cacao stays 0
        $this->assertSame(0, $mango->fresh()->stock_quantity);
        $this->assertSame(0, $cacao->fresh()->stock_quantity);

        $order->refresh()->load('items');
        $this->assertTrue($order->stock_deducted);
        $this->assertSame($handler->id, $order->personnel_id);
        // Revenue = 5*250 + 4*300 = 2450, Blended Cost = 5*124 + 4*150 = 1220
        // Order Profit = 1230 (driver_fee does not reduce order commission); 10% commission = 123.00
        $this->assertEquals(123.0, (float) $order->commission_amount);

        // Check Supplier A detail page shows Delivery Sourcing entry & exact spend (3 * 140 = 420)
        $this->actingAs($user)
            ->get("/suppliers/{$supplierA->id}")
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Suppliers/Show')
                ->where('supplier.sourcing_spend', 420)
                ->has('history', 1)
                ->where('history.0.type', 'delivery_sourcing')
            );
    }
}

<?php

namespace Tests\Feature;

use App\Models\Classification;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\InventoryStockLot;
use App\Models\Order;
use App\Models\Personnel;
use App\Models\Plant;
use App\Models\PlantLoss;
use App\Models\Supplier;
use App\Models\User;
use App\Services\RestockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PlantLossTest extends TestCase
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

    public function test_nursery_loss_uses_fifo_updates_stock_and_does_not_reduce_net_profit(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Grafted']);
        $supA = Supplier::create(['name' => 'Supplier A', 'status' => 'active']);
        $supB = Supplier::create(['name' => 'Supplier B', 'status' => 'active']);

        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Guimaras Mango',
            'size' => 'Medium',
            'price' => 250,
            'cost_price' => 80,
            'stock_quantity' => 0,
        ]);

        $restocks = app(RestockService::class);
        $restocks->recordRestock([
            'restocked_at' => '2026-12-01',
            'supplier_id' => $supA->id,
            'user_id' => $user->id,
            'stock_applied' => true,
            'items' => [['plant_id' => $plant->id, 'quantity' => 3, 'unit_cost' => 70]],
        ]);
        $restocks->recordRestock([
            'restocked_at' => '2026-12-10',
            'supplier_id' => $supB->id,
            'user_id' => $user->id,
            'stock_applied' => true,
            'items' => [['plant_id' => $plant->id, 'quantity' => 5, 'unit_cost' => 100]],
        ]);

        // Record a delivered sale: revenue 500, cost 140 (2 x 70 FIFO), commission 36 -> profit 324
        $customer = Customer::create(['first_name' => 'Ana', 'last_name' => 'Cruz', 'address' => 'Albay, Legazpi']);
        $staff = Personnel::create(['first_name' => 'Mia', 'last_name' => 'Sales', 'role' => 'sales_handler', 'default_commission_rate' => 0.1, 'status' => 'active']);
        $order = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $staff->id,
            'ordered_at' => '2026-12-15',
            'status' => 'delivered',
            'price_type' => 'retail',
            'commission_rate' => 0.1,
            'commission_amount' => 36,
        ]);
        $order->items()->create([
            'plant_id' => $plant->id,
            'quantity' => 2,
            'unit_price' => 250,
            'cost_price' => 70,
        ]);

        // Record 2 dead plants in Nursery (should consume 2 oldest from lot A: 2 x 70 = 140)
        $this->actingAs($user)
            ->post("/inventory/{$plant->id}/loss", [
                'quantity' => 2,
                'lost_at' => '2026-12-20',
                'location' => 'nursery',
                'stock_applied' => true,
                'notes' => 'Withered in shade',
            ])
            ->assertSessionHas('success');

        $plant->refresh();
        $this->assertSame(6, $plant->stock_quantity);

        $loss = PlantLoss::with('items.lotAllocations')->firstOrFail();
        $this->assertSame('nursery', $loss->location);
        $this->assertSame(2, $loss->total_units);
        $this->assertEquals(140.0, (float) $loss->total_cost);
        $this->assertCount(1, $loss->items->first()->lotAllocations);
        $this->assertEquals(70.0, (float) $loss->items->first()->lotAllocations->first()->unit_cost);

        // Dashboard Net Profit is NOT reduced by Nursery loss (still 500 - 140 - 36 = 324)
        $this->actingAs($user)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('analytics.kpis.net_profit', 324)
                ->where('analytics.kpis.total_nursery_plant_losses', 140)
                ->where('analytics.kpis.total_nursery_plant_loss_units', 2)
                ->where('analytics.kpis.total_delivery_plant_losses', 0)
            );

        // Sales Report Net Profit is NOT reduced either
        $this->actingAs($user)
            ->get('/reports?date_from=2026-12-01&date_to=2026-12-31')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.net_profit', 324)
                ->where('summary.nursery_plant_losses', 140)
                ->where('summary.delivery_plant_losses', 0)
            );
    }

    public function test_delivery_loss_with_preferred_lot_reduces_profit_and_trip_without_affecting_commission_and_restores_on_delete(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Grafted']);
        $supOld = Supplier::create(['name' => 'Old Supplier', 'status' => 'active']);
        $supNew = Supplier::create(['name' => 'New Supplier', 'status' => 'active']);

        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Rambutan XL',
            'size' => 'XL',
            'price' => 300,
            'cost_price' => 120,
            'stock_quantity' => 0,
        ]);

        $restocks = app(RestockService::class);
        $restocks->recordRestock([
            'restocked_at' => '2026-12-01',
            'supplier_id' => $supOld->id,
            'user_id' => $user->id,
            'stock_applied' => true,
            'items' => [['plant_id' => $plant->id, 'quantity' => 4, 'unit_cost' => 100]],
        ]);
        $restocks->recordRestock([
            'restocked_at' => '2026-12-10',
            'supplier_id' => $supNew->id,
            'user_id' => $user->id,
            'stock_applied' => true,
            'items' => [['plant_id' => $plant->id, 'quantity' => 3, 'unit_cost' => 150]],
        ]);

        $newLot = InventoryStockLot::where('plant_id', $plant->id)->where('supplier_id', $supNew->id)->firstOrFail();
        $oldLot = InventoryStockLot::where('plant_id', $plant->id)->where('supplier_id', $supOld->id)->firstOrFail();

        $customer = Customer::create(['first_name' => 'Leo', 'last_name' => 'Tan', 'address' => 'Albay, Legazpi']);
        $staff = Personnel::create(['first_name' => 'Jo', 'last_name' => 'Staff', 'role' => 'sales_handler', 'default_commission_rate' => 0.1, 'status' => 'active']);
        $delivery = Delivery::create([
            'delivery_date' => '2026-12-20',
            'area' => 'Albay',
            'driver_fee' => 100,
            'other_expenses' => 0,
            'status' => 'completed',
        ]);
        $order = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $staff->id,
            'delivery_id' => $delivery->id,
            'ordered_at' => '2026-12-20',
            'status' => 'delivered',
            'price_type' => 'retail',
            'commission_rate' => 0.1,
            'commission_amount' => 20, // untouched by delivery loss
        ]);
        $order->items()->create([
            'plant_id' => $plant->id,
            'quantity' => 2,
            'unit_price' => 300,
            'cost_price' => 100,
        ]);

        // Bulk Delivery loss selecting newLot first for 4 units -> takes 3 from newLot (450) + 1 from oldLot (100) = 550
        $this->actingAs($user)
            ->post('/inventory/losses/bulk', [
                'lost_at' => '2026-12-20',
                'location' => 'delivery',
                'delivery_id' => $delivery->id,
                'stock_applied' => true,
                'notes' => 'Broke on van',
                'items' => [
                    ['plant_id' => $plant->id, 'quantity' => 4, 'stock_lot_id' => $newLot->id],
                ],
            ])
            ->assertRedirect('/inventory?tab=losses');

        $this->assertSame(3, $plant->fresh()->stock_quantity);
        $this->assertSame(0, $newLot->fresh()->remaining_qty);
        $this->assertSame(3, $oldLot->fresh()->remaining_qty);

        // Staff commission remains unchanged at 20
        $this->assertEquals(20.0, (float) $order->fresh()->commission_amount);

        // Dashboard Net Profit: 600 revenue - 200 cost - 20 comm - 100 driver fee - 550 delivery loss = -270
        $this->actingAs($user)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('analytics.kpis.total_delivery_plant_losses', 550)
                ->where('analytics.kpis.net_profit', -270)
            );

        // Trip profit on Delivery Schedules reflects the linked delivery loss (600 - 200 - 100 - 550 = -250)
        $this->actingAs($user)
            ->get('/orders?tab=deliveries')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('deliveries.0.plant_losses_cost', 550)
                ->where('deliveries.0.plant_losses_units', 4)
                ->where('deliveries.0.total_profit', -250)
            );

        // Reports > Sales matches Dashboard (-270) and Reports > Losses shows breakdown + CSV export
        $this->actingAs($user)
            ->get('/reports?date_from=2026-12-20&date_to=2026-12-20')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.delivery_plant_losses', 550)
                ->where('summary.net_profit', -270)
                ->where('dailyTrend.0.profit', -270)
            );

        $this->actingAs($user)
            ->get('/reports?tab=losses&date_from=2026-12-20&date_to=2026-12-20')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('activeTab', 'losses')
                ->where('plantLossAnalytics.summary.delivery_units', 4)
                ->where('plantLossAnalytics.summary.delivery_cost', 550)
                ->where('plantLossAnalytics.topPlants.0.plant_name', 'Rambutan XL')
            );

        $this->actingAs($user)
            ->post('/reports/export', [
                'report_type' => 'Plant Losses Report',
                'date_from' => '2026-12-20',
                'date_to' => '2026-12-20',
            ])
            ->assertSessionHas('success');

        $this->assertDatabaseHas('export_history', ['report_type' => 'Plant Losses Report']);

        // Deleting the loss record restores exact quantities into both original FIFO lots
        $loss = PlantLoss::firstOrFail();
        $this->actingAs($user)
            ->delete("/inventory/losses/{$loss->id}")
            ->assertRedirect('/inventory?tab=losses');

        $this->assertSame(7, $plant->fresh()->stock_quantity);
        $this->assertSame(3, $newLot->fresh()->remaining_qty);
        $this->assertSame(4, $oldLot->fresh()->remaining_qty);
    }

    public function test_overstock_guard_and_history_only_loss_with_custom_unit_cost(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Seedlings']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Atis',
            'size' => 'Medium',
            'price' => 200,
            'cost_price' => 45,
            'stock_quantity' => 2,
        ]);

        // Blocked when quantity exceeds current stock
        $this->actingAs($user)
            ->post("/inventory/{$plant->id}/loss", [
                'quantity' => 5,
                'lost_at' => '2026-12-27',
                'location' => 'nursery',
                'stock_applied' => true,
            ])
            ->assertSessionHasErrors('items');
        $this->assertSame(2, $plant->fresh()->stock_quantity);

        // History-only allows logging old loss with editable unit cost and leaves stock untouched
        $this->actingAs($user)
            ->post("/inventory/{$plant->id}/loss", [
                'quantity' => 5,
                'lost_at' => '2026-11-15',
                'location' => 'nursery',
                'unit_cost' => 60,
                'stock_applied' => false,
                'notes' => 'Old unrecorded loss',
            ])
            ->assertSessionHas('success');

        $this->assertSame(2, $plant->fresh()->stock_quantity);
        $loss = PlantLoss::firstOrFail();
        $this->assertFalse($loss->stock_applied);
        $this->assertEquals(300.0, (float) $loss->total_cost);
    }
}

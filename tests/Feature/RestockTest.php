<?php

namespace Tests\Feature;

use App\Models\Classification;
use App\Models\Plant;
use App\Models\Restock;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RestockTest extends TestCase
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

    public function test_bulk_restock_updates_stock_costs_and_creates_batch_records(): void
    {
        $user = $this->makeAdmin();
        $fruit = Classification::create(['name' => 'Fruit Trees']);

        $calamansi = Plant::create([
            'classification_id' => $fruit->id,
            'name' => 'Calamansi',
            'price' => 100,
            'cost_price' => 40,
            'stock_quantity' => 5,
        ]);

        $mango = Plant::create([
            'classification_id' => $fruit->id,
            'name' => 'Mango',
            'price' => 250,
            'cost_price' => 90,
            'stock_quantity' => 2,
        ]);

        $today = now()->toDateString();

        $this->actingAs($user)
            ->post('/inventory/restocks/bulk', [
                'restocked_at' => $today,
                'source' => 'Laguna Nursery',
                'notes' => 'Morning restock delivery',
                'stock_applied' => true,
                'items' => [
                    ['plant_id' => $calamansi->id, 'quantity' => 10, 'unit_cost' => 45],
                    ['plant_id' => $mango->id, 'quantity' => 5, 'unit_cost' => null],
                ],
            ])
            ->assertRedirect('/inventory?tab=restocks')
            ->assertSessionHas('success');

        $calamansi->refresh();
        $mango->refresh();

        $this->assertSame(15, $calamansi->stock_quantity);
        $this->assertEquals(45.0, (float) $calamansi->cost_price);
        $this->assertEquals(40.0, (float) $calamansi->previous_cost_price);

        $this->assertSame(7, $mango->stock_quantity);
        $this->assertEquals(90.0, (float) $mango->cost_price);

        $restock = Restock::with('items')->firstOrFail();
        $this->assertSame($today, $restock->restocked_at);
        $this->assertSame('Laguna Nursery', $restock->source);
        $this->assertSame('Morning restock delivery', $restock->notes);
        $this->assertTrue($restock->stock_applied);
        $this->assertSame(15, $restock->total_units);
        // 10 * 45 + 5 * 90 = 450 + 450 = 900
        $this->assertEquals(900.0, (float) $restock->total_cost);
        $this->assertCount(2, $restock->items);
    }

    public function test_past_restock_history_only_does_not_change_stock_or_cost(): void
    {
        $user = $this->makeAdmin();
        $herbs = Classification::create(['name' => 'Herbs']);

        $basil = Plant::create([
            'classification_id' => $herbs->id,
            'name' => 'Basil',
            'price' => 80,
            'cost_price' => 30,
            'stock_quantity' => 12,
            'last_restocked_at' => '2026-12-05 10:00:00',
        ]);

        $this->actingAs($user)
            ->post('/inventory/restocks/bulk', [
                'restocked_at' => '2026-11-15',
                'source' => 'Backfill Notebook',
                'notes' => 'Already sold before tracking',
                'stock_applied' => false,
                'items' => [
                    ['plant_id' => $basil->id, 'quantity' => 20, 'unit_cost' => 25],
                ],
            ])
            ->assertRedirect('/inventory?tab=restocks')
            ->assertSessionHas('success');

        $basil->refresh();
        $this->assertSame(12, $basil->stock_quantity);
        $this->assertEquals(30.0, (float) $basil->cost_price);
        $this->assertSame('2026-12-05', $basil->last_restocked_at?->toDateString());

        $restock = Restock::with('items')->firstOrFail();
        $this->assertSame('2026-11-15', $restock->restocked_at);
        $this->assertFalse($restock->stock_applied);
        $this->assertSame(20, $restock->total_units);
        $this->assertEquals(500.0, (float) $restock->total_cost);
    }

    public function test_past_restock_with_stock_applied_adds_stock_without_overwriting_newer_cost_or_date(): void
    {
        $user = $this->makeAdmin();
        $palms = Classification::create(['name' => 'Palms']);

        $palm = Plant::create([
            'classification_id' => $palms->id,
            'name' => 'Areca Palm',
            'price' => 200,
            'cost_price' => 100,
            'stock_quantity' => 10,
            'last_restocked_at' => '2026-12-05 12:00:00',
        ]);

        $this->actingAs($user)
            ->post('/inventory/restocks/bulk', [
                'restocked_at' => '2026-11-20',
                'stock_applied' => true,
                'items' => [
                    ['plant_id' => $palm->id, 'quantity' => 4, 'unit_cost' => 75],
                ],
            ])
            ->assertRedirect('/inventory?tab=restocks');

        $palm->refresh();
        $this->assertSame(14, $palm->stock_quantity);
        $this->assertEquals(100.0, (float) $palm->cost_price);
        $this->assertSame('2026-12-05', $palm->last_restocked_at?->toDateString());
    }

    public function test_single_plant_restock_records_batch_with_past_date_and_notes(): void
    {
        $user = $this->makeAdmin();
        $citrus = Classification::create(['name' => 'Citrus']);

        $lemon = Plant::create([
            'classification_id' => $citrus->id,
            'name' => 'Lemon',
            'price' => 180,
            'cost_price' => 70,
            'stock_quantity' => 6,
        ]);

        $this->actingAs($user)
            ->post("/inventory/{$lemon->id}/restock", [
                'quantity' => 8,
                'cost_price' => 75,
                'restocked_at' => '2026-11-30',
                'source' => 'Direct Grower',
                'notes' => 'Single-plant dated entry',
                'stock_applied' => true,
            ])
            ->assertSessionHas('success');

        $lemon->refresh();
        $this->assertSame(14, $lemon->stock_quantity);
        $this->assertEquals(75.0, (float) $lemon->cost_price);
        $this->assertEquals(70.0, (float) $lemon->previous_cost_price);

        $restock = Restock::with('items')->firstOrFail();
        $this->assertSame('2026-11-30', $restock->restocked_at);
        $this->assertSame('Direct Grower', $restock->source);
        $this->assertSame('Single-plant dated entry', $restock->notes);
        $this->assertSame(8, $restock->total_units);
        $this->assertEquals(600.0, (float) $restock->total_cost);
    }

    public function test_deleting_restock_reverses_stock_only_when_stock_applied_and_guards_plant_deletion(): void
    {
        $user = $this->makeAdmin();
        $cat = Classification::create(['name' => 'Ornamentals']);

        $fern = Plant::create([
            'classification_id' => $cat->id,
            'name' => 'Boston Fern',
            'price' => 150,
            'cost_price' => 60,
            'stock_quantity' => 3,
        ]);

        $this->actingAs($user)->post('/inventory/restocks/bulk', [
            'restocked_at' => '2026-12-01',
            'stock_applied' => true,
            'items' => [['plant_id' => $fern->id, 'quantity' => 7, 'unit_cost' => 60]],
        ]);
        $appliedBatch = Restock::latest('id')->firstOrFail();

        $this->actingAs($user)->post('/inventory/restocks/bulk', [
            'restocked_at' => '2026-10-01',
            'stock_applied' => false,
            'items' => [['plant_id' => $fern->id, 'quantity' => 15, 'unit_cost' => 50]],
        ]);
        $historyBatch = Restock::latest('id')->firstOrFail();

        $fern->refresh();
        $this->assertSame(10, $fern->stock_quantity);

        // Cannot delete a plant referenced by restock_items
        $this->actingAs($user)
            ->delete("/inventory/{$fern->id}")
            ->assertSessionHas('error');
        $this->assertDatabaseHas('plants', ['id' => $fern->id]);

        // Deleting history-only batch leaves stock untouched
        $this->actingAs($user)
            ->delete("/inventory/restocks/{$historyBatch->id}")
            ->assertRedirect('/inventory?tab=restocks')
            ->assertSessionHas('success');
        $this->assertSame(10, $fern->fresh()->stock_quantity);

        // Manually reduce stock below 7 so deletion tests clamping to >= 0
        $fern->update(['stock_quantity' => 4]);

        $this->actingAs($user)
            ->delete("/inventory/restocks/{$appliedBatch->id}")
            ->assertRedirect('/inventory?tab=restocks')
            ->assertSessionHas('success');
        $this->assertSame(0, $fern->fresh()->stock_quantity);
    }

    public function test_bulk_restock_validation_and_restocks_tab_props(): void
    {
        $user = $this->makeAdmin();
        $cat = Classification::create(['name' => 'Herbs']);
        $mint = Plant::create(['classification_id' => $cat->id, 'name' => 'Mint', 'price' => 60, 'stock_quantity' => 4]);

        // Empty items rejected
        $this->actingAs($user)
            ->post('/inventory/restocks/bulk', [
                'restocked_at' => '2026-12-08',
                'stock_applied' => true,
                'items' => [],
            ])
            ->assertSessionHasErrors('items');

        // Duplicate plant_id rejected
        $this->actingAs($user)
            ->post('/inventory/restocks/bulk', [
                'restocked_at' => '2026-12-08',
                'stock_applied' => true,
                'items' => [
                    ['plant_id' => $mint->id, 'quantity' => 2],
                    ['plant_id' => $mint->id, 'quantity' => 3],
                ],
            ])
            ->assertSessionHasErrors('items.1.plant_id');

        // Invalid date & qty < 1 rejected
        $this->actingAs($user)
            ->post('/inventory/restocks/bulk', [
                'restocked_at' => 'not-a-date',
                'stock_applied' => true,
                'items' => [
                    ['plant_id' => $mint->id, 'quantity' => 0],
                ],
            ])
            ->assertSessionHasErrors(['restocked_at', 'items.0.quantity']);

        $this->actingAs($user)
            ->get('/inventory?tab=restocks')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Inventory/Index')
                ->where('activeTab', 'restocks')
                ->has('allPlants', 1)
                ->has('restocks', 0)
            );
    }

    public function test_restock_records_creating_user_and_recent_check_flags_within_three_days_without_false_alarms(): void
    {
        $staffA = User::create([
            'username' => 'maria',
            'name' => 'Maria Staff',
            'email' => 'maria@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
        $staffB = User::create([
            'username' => 'jose',
            'name' => 'Jose Staff',
            'email' => 'jose@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);

        $fruit = Classification::create(['name' => 'Fruit Trees']);
        $calamansi = Plant::create(['classification_id' => $fruit->id, 'name' => 'Calamansi', 'price' => 100, 'cost_price' => 40, 'stock_quantity' => 5]);
        $basil = Plant::create(['classification_id' => $fruit->id, 'name' => 'Basil', 'price' => 80, 'cost_price' => 30, 'stock_quantity' => 5]);
        $mango = Plant::create(['classification_id' => $fruit->id, 'name' => 'Mango', 'price' => 250, 'cost_price' => 90, 'stock_quantity' => 5]);

        $today = now()->toDateString();
        $fourDaysAgo = now()->subDays(4)->toDateString();

        // Staff A logs a stock-applied restock for Calamansi today
        $this->actingAs($staffA)
            ->post('/inventory/restocks/bulk', [
                'restocked_at' => $today,
                'source' => 'Rhose Lat',
                'stock_applied' => true,
                'items' => [
                    ['plant_id' => $calamansi->id, 'quantity' => 12, 'unit_cost' => 40],
                ],
            ])
            ->assertRedirect('/inventory?tab=restocks');

        // Staff A logs an older restock for Basil 4 days ago (outside 3-day window)
        $this->actingAs($staffA)
            ->post('/inventory/restocks/bulk', [
                'restocked_at' => $fourDaysAgo,
                'source' => 'Older Batch',
                'stock_applied' => true,
                'items' => [
                    ['plant_id' => $basil->id, 'quantity' => 8, 'unit_cost' => 30],
                ],
            ])
            ->assertRedirect('/inventory?tab=restocks');

        // Staff A logs a history-only entry for Mango today (should not trigger stock-restock alerts)
        $this->actingAs($staffA)
            ->post("/inventory/{$mango->id}/restock", [
                'quantity' => 6,
                'restocked_at' => $today,
                'stock_applied' => false,
            ])
            ->assertRedirect();

        $todayBatch = Restock::where('source', 'Rhose Lat')->firstOrFail();
        $this->assertSame($staffA->id, $todayBatch->user_id);

        // Staff B checks Calamansi -> flagged with Staff A's name, 'today', and overlapping plant
        $this->actingAs($staffB)
            ->getJson("/inventory/restocks/recent-check?plant_ids={$calamansi->id}&restocked_at={$today}")
            ->assertOk()
            ->assertJsonPath('window_days', 3)
            ->assertJsonCount(1, 'matching_restocks')
            ->assertJsonPath('matching_restocks.0.id', $todayBatch->id)
            ->assertJsonPath('matching_restocks.0.when_label', 'today')
            ->assertJsonPath('matching_restocks.0.recorded_by', 'Maria Staff')
            ->assertJsonPath('matching_restocks.0.matching_items.0.plant_id', $calamansi->id)
            ->assertJsonPath('matching_restocks.0.matching_items.0.quantity', 12)
            ->assertJsonCount(1, 'recent_restocks');

        // Staff B checks Basil -> no matching overlap within 3 days (4 days ago is excluded, Mango history-only is excluded)
        $this->actingAs($staffB)
            ->getJson("/inventory/restocks/recent-check?plant_ids={$basil->id}&restocked_at={$today}")
            ->assertOk()
            ->assertJsonCount(0, 'matching_restocks')
            ->assertJsonCount(1, 'recent_restocks')
            ->assertJsonPath('recent_restocks.0.id', $todayBatch->id);
    }
}

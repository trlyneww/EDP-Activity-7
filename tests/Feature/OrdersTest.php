<?php

namespace Tests\Feature;

use App\Models\Classification;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\DeliveryOrderItem;
use App\Models\Expense;
use App\Models\Order;
use App\Models\Personnel;
use App\Models\Plant;
use App\Models\Supplier;
use App\Models\TelegramRoute;
use App\Models\TelegramSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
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
            'discounted_price' => 220,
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
                'price_type' => 'discounted',
                'order_discount' => 20,
                'commission_rate' => 0.10,
                'items' => [
                    ['plant_id' => $plant->id, 'quantity' => 3, 'item_discount' => 10],
                ],
            ])
            ->assertSessionHas('success');

        // Pending orders must NOT deduct stock until delivered/completed.
        $this->assertSame(20, $plant->fresh()->stock_quantity);

        $order = Order::with('items')->firstOrFail();
        $this->assertFalse($order->stock_deducted);
        $this->assertEquals(210.0, (float) $order->items[0]->unit_price); // 220 - 10 bulk disc
        $this->assertEquals(10.0, (float) $order->items[0]->item_discount);
        $this->assertEquals(0.0, (float) $order->commission_amount); // no commission until delivered

        $this->actingAs($user)
            ->get('/orders')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Index')
                ->has('orders.data', 1)
                ->where('orders.data.0.items.0.base_unit_price', 220)
                ->where('orders.data.0.items.0.item_discount', 10)
            );

        $this->actingAs($user)
            ->patch("/orders/{$order->id}/status", ['status' => 'delivered'])
            ->assertSessionHas('success');
        $order->refresh();
        $this->assertSame('delivered', $order->status);
        $this->assertTrue($order->stock_deducted);
        $this->assertSame(17, $plant->fresh()->stock_quantity);
        // ((3 * 210 - 20) - 3 * 100) * 0.10 = (610 - 300) * 0.10 = 31.0
        $this->assertEquals(31.0, (float) $order->commission_amount);

        // Editing with base_unit_price + item_discount must not double-discount
        $this->actingAs($user)
            ->put("/orders/{$order->id}", [
                'customer_id' => $customer->id,
                'personnel_id' => $staff->id,
                'ordered_at' => '2026-12-05',
                'status' => 'delivered',
                'price_type' => 'pickup',
                'order_discount' => 0,
                'commission_rate' => 0.10,
                'items' => [
                    ['plant_id' => $plant->id, 'quantity' => 3, 'unit_price' => 250, 'item_discount' => 20],
                ],
            ])
            ->assertSessionHas('success');
        $order->refresh()->load('items');
        $this->assertSame(17, $plant->fresh()->stock_quantity);
        $this->assertEquals(230.0, (float) $order->items[0]->unit_price);
        $this->assertEquals(20.0, (float) $order->items[0]->item_discount);

        $this->actingAs($user)
            ->delete("/orders/{$order->id}")
            ->assertSessionHas('success');
        $this->assertSame(20, $plant->fresh()->stock_quantity);
        $this->assertDatabaseCount('orders', 0);

        // Creating and deleting a pending order leaves stock untouched
        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'personnel_id' => $staff->id,
                'ordered_at' => '2026-12-06',
                'status' => 'will_order',
                'price_type' => 'retail',
                'items' => [
                    ['plant_id' => $plant->id, 'quantity' => 4],
                ],
            ])
            ->assertSessionHas('success');
        $this->assertSame(20, $plant->fresh()->stock_quantity);

        $pendingOrder = Order::firstOrFail();
        $this->actingAs($user)
            ->delete("/orders/{$pendingOrder->id}")
            ->assertSessionHas('success');
        $this->assertSame(20, $plant->fresh()->stock_quantity);
    }

    public function test_orders_support_column_sorting(): void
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
            'price' => 100,
            'cost_price' => 40,
            'stock_quantity' => 50,
        ]);
        $zara = Customer::create(['first_name' => 'Zara', 'last_name' => 'Lim', 'lead_status' => 'converted']);
        $ana = Customer::create(['first_name' => 'Ana', 'last_name' => 'Reyes', 'lead_status' => 'new']);

        $small = Order::create([
            'customer_id' => $zara->id,
            'ordered_at' => '2026-12-01',
            'status' => 'will_order',
            'price_type' => 'retail',
        ]);
        $small->items()->create(['plant_id' => $plant->id, 'quantity' => 1, 'unit_price' => 100, 'cost_price' => 40]);

        $large = Order::create([
            'customer_id' => $ana->id,
            'ordered_at' => '2026-12-02',
            'status' => 'delivered',
            'price_type' => 'retail',
        ]);
        $large->items()->create(['plant_id' => $plant->id, 'quantity' => 5, 'unit_price' => 100, 'cost_price' => 40]);

        $this->actingAs($user)
            ->get('/orders?sort=net_total&dir=desc')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Index')
                ->where('filters.sort', 'net_total')
                ->where('filters.dir', 'desc')
                ->where('orders.data.0.id', $large->id)
                ->where('orders.data.1.id', $small->id)
            );

        $this->actingAs($user)
            ->get('/orders?sort=customer&dir=asc')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.data.0.id', $large->id)
                ->where('orders.data.1.id', $small->id)
            );

        $this->actingAs($user)
            ->get('/orders?sort=items_qty&dir=asc')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.data.0.id', $small->id)
            );

        $this->actingAs($user)
            ->get('/orders?sort=status&dir=asc')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.data.0.status', 'delivered')
            );
    }

    public function test_orders_can_be_sorted_and_searched_by_customer_address(): void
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
            'name' => 'Calamansi',
            'price' => 100,
            'cost_price' => 40,
            'stock_quantity' => 20,
        ]);

        $sorsogonCustomer = Customer::create([
            'first_name' => 'Juan',
            'last_name' => 'Cruz',
            'address' => 'Sorsogon, Bulan',
            'lead_status' => 'converted',
        ]);
        $albayCustomer = Customer::create([
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'address' => 'Albay, Legazpi',
            'lead_status' => 'converted',
        ]);
        $naCustomer = Customer::create([
            'first_name' => 'Noel',
            'last_name' => 'Bautista',
            'address' => 'N/A',
            'lead_status' => 'converted',
        ]);

        $sorsogonOrder = Order::create([
            'customer_id' => $sorsogonCustomer->id,
            'ordered_at' => '2026-12-01',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $sorsogonOrder->items()->create(['plant_id' => $plant->id, 'quantity' => 1, 'unit_price' => 100, 'cost_price' => 40]);

        $albayOrder = Order::create([
            'customer_id' => $albayCustomer->id,
            'ordered_at' => '2026-12-02',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $albayOrder->items()->create(['plant_id' => $plant->id, 'quantity' => 1, 'unit_price' => 100, 'cost_price' => 40]);

        $naOrder = Order::create([
            'customer_id' => $naCustomer->id,
            'ordered_at' => '2026-12-03',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $naOrder->items()->create(['plant_id' => $plant->id, 'quantity' => 1, 'unit_price' => 100, 'cost_price' => 40]);

        $this->actingAs($user)
            ->get('/orders?sort=address&dir=asc')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Index')
                ->where('filters.sort', 'address')
                ->where('filters.dir', 'asc')
                ->where('orders.data.0.id', $albayOrder->id)
                ->where('orders.data.0.customer_address', 'Albay, Legazpi')
                ->where('orders.data.1.id', $sorsogonOrder->id)
                ->where('orders.data.2.id', $naOrder->id)
            );

        $this->actingAs($user)
            ->get('/orders?search=Sorsogon')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->has('orders.data', 1)
                ->where('orders.data.0.id', $sorsogonOrder->id)
            );
    }

    public function test_cancelling_order_restores_stock_resets_commission_and_excludes_from_pipeline_and_deliveries(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
        $class = Classification::create(['name' => 'Grafted']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Guyabano',
            'price' => 300,
            'cost_price' => 100,
            'stock_quantity' => 10,
        ]);
        $customer = Customer::create([
            'first_name' => 'Rosa',
            'last_name' => 'Mendez',
            'address' => 'Albay, Daraga',
            'lead_status' => 'converted',
        ]);
        $handler = Personnel::create([
            'first_name' => 'Nena',
            'last_name' => 'Lopez',
            'role' => 'sales_handler',
            'default_commission_rate' => 0.10,
            'status' => 'active',
        ]);

        // Create a delivered order (stock 10 -> 7, commission = 10% * (900 - 300) = 60)
        $this->actingAs($user)->post('/orders', [
            'customer_id' => $customer->id,
            'personnel_id' => $handler->id,
            'ordered_at' => '2026-12-11',
            'status' => 'delivered',
            'price_type' => 'retail',
            'items' => [['plant_id' => $plant->id, 'quantity' => 3]],
        ]);

        $order = Order::firstOrFail();
        $this->assertSame(7, $plant->fresh()->stock_quantity);
        $this->assertEquals(60.0, (float) $order->commission_amount);

        // Cancel delivered order -> restores stock to 10, resets commission to 0, removes from realized sales & pipeline
        $this->actingAs($user)
            ->patch("/orders/{$order->id}/status", ['status' => 'cancelled'])
            ->assertSessionHas('success');

        $order->refresh();
        $this->assertSame('cancelled', $order->status);
        $this->assertFalse((bool) $order->stock_deducted);
        $this->assertEquals(0.0, (float) $order->commission_amount);
        $this->assertSame(10, $plant->fresh()->stock_quantity);

        $this->actingAs($user)
            ->get('/')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('analytics.kpis.net_revenue', 0)
                ->where('analytics.kpis.net_profit', 0)
                ->where('analytics.kpis.pipeline_value', 0)
                ->where('analytics.kpis.pending_orders_count', 0)
                ->where('analytics.status_breakdown.5.status', 'cancelled')
                ->where('analytics.status_breakdown.5.order_count', 1)
            );

        // Create another waiting_delivery order and schedule it, then cancel it -> unlinks delivery_id and excludes from planner
        $this->actingAs($user)->post('/orders', [
            'customer_id' => $customer->id,
            'personnel_id' => $handler->id,
            'ordered_at' => '2026-12-11',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
            'items' => [['plant_id' => $plant->id, 'quantity' => 2]],
        ]);
        $scheduledOrder = Order::latest('id')->firstOrFail();

        $this->actingAs($user)->post('/deliveries', [
            'delivery_date' => '2026-12-12',
            'area' => 'Albay',
            'status' => 'scheduled',
            'order_ids' => [$scheduledOrder->id],
        ]);
        $this->assertNotNull($scheduledOrder->fresh()->delivery_id);

        $this->actingAs($user)
            ->patch("/orders/{$scheduledOrder->id}/status", ['status' => 'cancelled'])
            ->assertSessionHas('success');

        $this->assertNull($scheduledOrder->fresh()->delivery_id);

        $plannerOrders = app(\App\Services\DeliveryService::class)->getPlannerOrders();
        $this->assertCount(0, $plannerOrders);
    }

    public function test_allows_will_pickup_order_with_no_items_in_pos_quick_entry_and_telegram_while_blocking_other_statuses(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
        $customer = Customer::create([
            'first_name' => 'Liza',
            'last_name' => 'Mendoza',
            'contact_no' => '09171234567',
            'address' => 'Albay, Legazpi',
            'lead_status' => 'new',
        ]);
        $handler = Personnel::create([
            'first_name' => 'Blanidel',
            'last_name' => 'Tuazon',
            'role' => 'sales_handler',
            'default_commission_rate' => 0.10,
            'status' => 'active',
        ]);

        TelegramSetting::current()->update([
            'enabled' => true,
            'bot_token' => '123456:ABC-TEST-TOKEN-9999',
        ]);
        TelegramRoute::where('route_key', 'pickup')->update([
            'chat_id' => '-100333',
            'chat_title' => 'Pick-up',
            'enabled' => true,
        ]);

        Http::fake([
            'https://api.telegram.org/bot*/sendMessage' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 55],
            ], 200),
        ]);

        // 1. Add Order with status = will_pickup & 0 items -> succeeds + sends Pick-up Telegram alert
        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'personnel_id' => $handler->id,
                'ordered_at' => '2026-12-11',
                'status' => 'will_pickup',
                'price_type' => 'pickup',
                'items' => [],
            ])
            ->assertSessionHas('success');

        $pickupOrder = Order::firstOrFail();
        $this->assertSame('will_pickup', $pickupOrder->status);
        $this->assertCount(0, $pickupOrder->items);

        Http::assertSent(function (HttpClientRequest $req): bool {
            return str_contains($req->url(), '/sendMessage')
                && (string) $req['chat_id'] === '-100333'
                && str_contains((string) $req['text'], 'Liza Mendoza')
                && str_contains((string) $req['text'], 'No plants selected yet');
        });

        // 2. Will Order with 0 items also succeeds in Add Order & Quick Entry
        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'personnel_id' => $handler->id,
                'ordered_at' => '2026-12-11',
                'status' => 'will_order',
                'price_type' => 'retail',
                'items' => [],
            ])
            ->assertSessionHas('success');

        $willOrder = Order::latest('id')->firstOrFail();
        $this->assertSame('will_order', $willOrder->status);
        $this->assertCount(0, $willOrder->items);

        // 3. Other statuses (like waiting_delivery) with 0 items still fail validation
        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'personnel_id' => $handler->id,
                'ordered_at' => '2026-12-11',
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'items' => [],
            ])
            ->assertSessionHasErrors('items');

        // 4. Quick Entry with status = will_pickup or will_order & 0 items saves an order (mode: order)
        $this->actingAs($user)
            ->postJson('/orders/quick-entry', [
                'full_name' => 'Marlon Cruz',
                'contact_no' => '09180002222',
                'personnel_id' => $handler->id,
                'status' => 'will_pickup',
                'price_type' => 'pickup',
                'items' => [],
            ])
            ->assertStatus(201)
            ->assertJsonPath('mode', 'order')
            ->assertJsonPath('order.status', 'will_pickup')
            ->assertJsonCount(0, 'order.items');

        $this->actingAs($user)
            ->postJson('/orders/quick-entry', [
                'full_name' => 'Rico Santos',
                'contact_no' => '09180003333',
                'personnel_id' => $handler->id,
                'status' => 'will_order',
                'price_type' => 'retail',
                'items' => [],
            ])
            ->assertStatus(201)
            ->assertJsonPath('mode', 'order')
            ->assertJsonPath('order.status', 'will_order')
            ->assertJsonCount(0, 'order.items');

        // 5. Quick Entry with status = waiting_delivery & 0 items stays customer_only lead
        $this->actingAs($user)
            ->postJson('/orders/quick-entry', [
                'full_name' => 'Gina Torres',
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'items' => [],
            ])
            ->assertStatus(201)
            ->assertJsonPath('mode', 'customer_only');
    }

    public function test_reverting_delivered_standalone_order_to_waiting_delivery_reverts_revenue_profit_stock_and_records(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
        $class = Classification::create(['name' => 'Fruit Trees']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Avocado',
            'price' => 300,
            'cost_price' => 100,
            'stock_quantity' => 15,
        ]);
        $customer = Customer::create([
            'first_name' => 'Elena',
            'last_name' => 'Gomez',
            'address' => 'Albay, Legazpi',
            'lead_status' => 'converted',
        ]);
        $handler = Personnel::create([
            'first_name' => 'Liza',
            'last_name' => 'Reyes',
            'role' => 'sales_handler',
            'default_commission_rate' => 0.10,
            'status' => 'active',
        ]);

        // Create as delivered: 4 x 300 = 1200 revenue, 400 cost, 800 GP -> commission 80, net profit 720
        $this->actingAs($user)->post('/orders', [
            'customer_id' => $customer->id,
            'personnel_id' => $handler->id,
            'ordered_at' => '2026-12-11',
            'status' => 'delivered',
            'price_type' => 'retail',
            'items' => [['plant_id' => $plant->id, 'quantity' => 4]],
        ])->assertSessionHas('success');

        $order = Order::firstOrFail();
        $this->assertSame(11, $plant->fresh()->stock_quantity);
        $this->assertEquals(80.0, (float) $order->commission_amount);

        // Revert to waiting_delivery via status dropdown endpoint
        $this->actingAs($user)
            ->patch("/orders/{$order->id}/status", ['status' => 'waiting_delivery'])
            ->assertSessionHas('success');

        $order->refresh()->load('items');
        $this->assertSame('waiting_delivery', $order->status);
        $this->assertFalse((bool) $order->stock_deducted);
        $this->assertEquals(0.0, (float) $order->commission_amount);
        $this->assertSame(0, (int) $order->items[0]->delivered_quantity);
        $this->assertSame(0, (int) $order->items[0]->stock_deducted_qty);
        $this->assertSame(15, $plant->fresh()->stock_quantity);

        // Dashboard realized revenue/profit drops to 0 and pipeline includes the reverted order
        $this->actingAs($user)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('analytics.kpis.total_orders', 0)
                ->where('analytics.kpis.net_revenue', 0)
                ->where('analytics.kpis.net_profit', 0)
                ->where('analytics.kpis.pipeline_value', 1200)
                ->where('analytics.kpis.pending_orders_count', 1)
            );

        // Reports > Sales & Profit shows 0 realized sales/profit/commissions
        $this->actingAs($user)
            ->get('/reports?tab=sales')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.order_count', 0)
                ->where('summary.net_revenue', 0)
                ->where('summary.net_profit', 0)
                ->where('summary.commissions', 0)
            );

        // Personnel sales handler stats revert to 0
        $this->actingAs($user)
            ->get('/personnel')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('personnel.0.orders_count', 0)
                ->where('personnel.0.net_sales', 0)
                ->where('personnel.0.commission_total', 0)
            );

        // Customers total_spent reverts to 0
        $this->actingAs($user)
            ->get('/customers')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('customers.data.0.total_spent', 0)
            );
    }

    public function test_reverting_delivered_orders_from_completed_delivery_trip_updates_trip_planner_and_reports(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
        $class = Classification::create(['name' => 'Grafted']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Durian',
            'price' => 400,
            'cost_price' => 150,
            'stock_quantity' => 20,
        ]);
        $c1 = Customer::create([
            'first_name' => 'Anna',
            'last_name' => 'Cruz',
            'address' => 'Sorsogon, Gubat',
            'lead_status' => 'converted',
        ]);
        $c2 = Customer::create([
            'first_name' => 'Ben',
            'last_name' => 'Dizon',
            'address' => 'Sorsogon, Bulan',
            'lead_status' => 'converted',
        ]);
        $driver = Personnel::create([
            'first_name' => 'Rico',
            'last_name' => 'Vega',
            'role' => 'driver',
            'default_trip_fee' => 500,
            'status' => 'active',
        ]);

        $order1 = Order::create([
            'customer_id' => $c1->id,
            'ordered_at' => '2026-12-10',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $order1->items()->create(['plant_id' => $plant->id, 'quantity' => 2, 'unit_price' => 400, 'cost_price' => 150]);

        $order2 = Order::create([
            'customer_id' => $c2->id,
            'ordered_at' => '2026-12-10',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $order2->items()->create(['plant_id' => $plant->id, 'quantity' => 3, 'unit_price' => 400, 'cost_price' => 150]);

        // Schedule & complete a 2-order delivery trip (driver fee 500, other expenses 100)
        $this->actingAs($user)->post('/deliveries', [
            'delivery_date' => '2026-12-11',
            'area' => 'Sorsogon',
            'personnel_id' => $driver->id,
            'driver_fee' => 500,
            'other_expenses' => 100,
            'status' => 'completed',
            'order_ids' => [$order1->id, $order2->id],
        ])->assertRedirect('/orders?tab=deliveries');

        $trip = Delivery::firstOrFail();
        $this->assertSame('completed', $trip->status);
        $this->assertSame(15, $plant->fresh()->stock_quantity);
        $this->assertCount(2, DeliveryOrderItem::where('delivery_id', $trip->id)->get());

        // Revert order1 back to waiting_delivery -> unlinks delivery_id, deletes its trip item, stays reschedule-ready
        $this->actingAs($user)
            ->patch("/orders/{$order1->id}/status", ['status' => 'waiting_delivery'])
            ->assertSessionHas('success');

        $order1->refresh();
        $this->assertSame('waiting_delivery', $order1->status);
        $this->assertNull($order1->delivery_id);
        $this->assertSame(17, $plant->fresh()->stock_quantity);
        $this->assertCount(1, DeliveryOrderItem::where('delivery_id', $trip->id)->get());

        // Trip remains completed with only order2 (3 plants, 1200 rev) and order1 returns to planner
        $this->actingAs($user)
            ->get('/orders?tab=deliveries')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('deliveryCandidates', 1)
                ->where('deliveryCandidates.0.id', $order1->id)
                ->has('deliveries', 1)
                ->where('deliveries.0.orders_count', 1)
                ->where('deliveries.0.total_plants', 3)
                ->where('deliveries.0.total_revenue', 1200)
            );

        $this->actingAs($user)
            ->get('/reports?tab=deliveries')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('deliveryAnalytics.summary.total_trips', 1)
                ->where('deliveryAnalytics.summary.total_orders', 1)
                ->where('deliveryAnalytics.summary.total_plants', 3)
                ->where('deliveryAnalytics.summary.total_revenue', 1200)
            );

        // Now revert the remaining order2 via Edit Order (PUT /orders/{id}) -> emptied trip cancels, no phantom driver fee or expenses!
        $this->actingAs($user)
            ->put("/orders/{$order2->id}", [
                'customer_id' => $c2->id,
                'personnel_id' => $driver->id,
                'ordered_at' => '2026-12-10',
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'items' => [
                    ['plant_id' => $plant->id, 'quantity' => 3],
                ],
            ])
            ->assertSessionHas('success');

        $order2->refresh();
        $trip->refresh();
        $this->assertSame('waiting_delivery', $order2->status);
        $this->assertNull($order2->delivery_id);
        $this->assertSame('cancelled', $trip->status);
        $this->assertNull($trip->completed_at);
        $this->assertSame(20, $plant->fresh()->stock_quantity);
        $this->assertCount(0, DeliveryOrderItem::where('delivery_id', $trip->id)->get());

        $this->actingAs($user)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('analytics.kpis.net_revenue', 0)
                ->where('analytics.kpis.net_profit', 0)
                ->where('analytics.kpis.total_driver_fees', 0)
                ->where('analytics.kpis.total_other_expenses', 0)
            );

        $this->actingAs($user)
            ->get('/reports?tab=deliveries')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('deliveryAnalytics.summary.total_trips', 0)
                ->where('deliveryAnalytics.summary.total_driver_fees', 0)
                ->where('deliveryAnalytics.summary.total_other_expenses', 0)
                ->where('deliveryAnalytics.summary.total_profit', 0)
            );

        $this->actingAs($user)
            ->get('/personnel')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('personnel.0.trips_count', 0)
                ->where('personnel.0.driver_fee_total', 0)
            );
    }

    public function test_reverting_partial_delivery_to_zero_clears_trip_items_and_cancels_emptied_trip(): void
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
            'name' => 'Rambutan',
            'price' => 250,
            'cost_price' => 100,
            'stock_quantity' => 10,
        ]);
        $customer = Customer::create([
            'first_name' => 'Nora',
            'last_name' => 'Perez',
            'address' => 'Albay, Tabaco',
            'lead_status' => 'converted',
        ]);

        $order = Order::create([
            'customer_id' => $customer->id,
            'ordered_at' => '2026-12-10',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $item = $order->items()->create(['plant_id' => $plant->id, 'quantity' => 4, 'unit_price' => 250, 'cost_price' => 100]);

        $this->actingAs($user)->post('/deliveries', [
            'delivery_date' => '2026-12-11',
            'area' => 'Albay',
            'driver_fee' => 300,
            'other_expenses' => 50,
            'status' => 'completed',
            'order_ids' => [$order->id],
            'delivered_items' => [
                ['order_item_id' => $item->id, 'quantity' => 2],
            ],
        ])->assertRedirect('/orders?tab=deliveries');

        $trip = Delivery::firstOrFail();
        $this->assertSame('partially_delivered', $order->fresh()->status);
        $this->assertSame(8, $plant->fresh()->stock_quantity);
        $this->assertCount(1, DeliveryOrderItem::where('delivery_id', $trip->id)->get());

        // Set delivered quantity back to 0 via partial fulfillment drawer
        $this->actingAs($user)
            ->patch("/orders/{$order->id}/fulfillment", [
                'items' => [['order_item_id' => $item->id, 'delivered_quantity' => 0]],
            ])
            ->assertSessionHas('success');

        $this->assertSame('waiting_delivery', $order->fresh()->status);
        $this->assertSame(10, $plant->fresh()->stock_quantity);
        $this->assertCount(0, DeliveryOrderItem::where('delivery_id', $trip->id)->get());
        $this->assertSame('cancelled', $trip->fresh()->status);
    }

    public function test_single_order_delivery_records_date_trip_expenses_sourcing_and_handles_scheduled_trips_and_pickup(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
        $class = Classification::create(['name' => 'Grafted']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Pomelo',
            'price' => 300,
            'cost_price' => 100,
            'stock_quantity' => 5,
        ]);
        $supplier = Supplier::create(['name' => 'Bicol Nursery Supply', 'status' => 'active']);
        $c1 = Customer::create([
            'first_name' => 'Carla',
            'last_name' => 'Vera',
            'address' => 'Sorsogon, Gubat',
            'lead_status' => 'converted',
        ]);
        $c2 = Customer::create([
            'first_name' => 'Dante',
            'last_name' => 'Solis',
            'address' => 'Albay, Legazpi',
            'lead_status' => 'converted',
        ]);
        $c3 = Customer::create([
            'first_name' => 'Faye',
            'last_name' => 'Ramos',
            'address' => 'Albay, Daraga',
            'lead_status' => 'converted',
        ]);
        $handler = Personnel::create([
            'first_name' => 'Mina',
            'last_name' => 'Cruz',
            'role' => 'sales_handler',
            'default_commission_rate' => 0.10,
            'status' => 'active',
        ]);
        $driver = Personnel::create([
            'first_name' => 'Toby',
            'last_name' => 'Lim',
            'role' => 'driver',
            'default_trip_fee' => 800,
            'status' => 'active',
        ]);

        // 1. Standalone Waiting Delivery order (need 4: 2 own stock + 2 sourced @ 130) -> Delivery Trip mode
        $order1 = Order::create([
            'customer_id' => $c1->id,
            'personnel_id' => $handler->id,
            'ordered_at' => '2026-12-10',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
            'commission_rate' => 0.10,
        ]);
        $order1->items()->create(['plant_id' => $plant->id, 'quantity' => 4, 'unit_price' => 300, 'cost_price' => 100]);

        $this->actingAs($user)
            ->patch("/orders/{$order1->id}/status", [
                'status' => 'delivered',
                'record_delivery' => true,
                'delivery_date' => '2026-12-12',
                'area' => 'Gubat, Sorsogon',
                'personnel_id' => $driver->id,
                'driver_fee' => 400,
                'other_expenses' => 100,
                'notes' => 'Delivered at market',
                'sourcing' => [
                    ['plant_id' => $plant->id, 'supplier_id' => $supplier->id, 'quantity' => 2, 'unit_cost' => 130],
                ],
            ])
            ->assertSessionHas('success');

        $order1->refresh();
        $trip1 = Delivery::findOrFail($order1->delivery_id);
        $this->assertSame('delivered', $order1->status);
        $this->assertSame('2026-12-12', $order1->delivered_at);
        $this->assertSame('completed', $trip1->status);
        $this->assertSame('2026-12-12', $trip1->delivery_date);
        $this->assertSame('Gubat, Sorsogon', $trip1->area);
        $this->assertEquals(400.0, (float) $trip1->driver_fee);
        $this->assertEquals(100.0, (float) $trip1->other_expenses);
        // Only 2 own-stock plants deducted (5 -> 3); sourced 2 @ 130
        $this->assertSame(3, $plant->fresh()->stock_quantity);
        // Cost: 2*100 + 2*130 = 460. Net: 1200. Order profit = 1200 - 460 = 740 (trip costs do not reduce commission) -> comm = 74.0
        $this->assertEquals(74.0, (float) $order1->commission_amount);
        $this->assertSame(1, Expense::where('delivery_id', $trip1->id)->count());

        // Appears in Delivery Schedules & Personnel driver stats
        $this->actingAs($user)
            ->get('/orders?tab=deliveries')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('deliveries', 1)
                ->where('deliveries.0.id', $trip1->id)
                ->where('deliveries.0.area', 'Gubat, Sorsogon')
                ->where('deliveries.0.driver_fee', 400)
                ->where('deliveries.0.other_expenses', 100)
            );

        // 2. Order on a multi-order scheduled trip -> completing single order detaches only itself while keeping remaining order scheduled
        $order2 = Order::create([
            'customer_id' => $c2->id,
            'ordered_at' => '2026-12-11',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $order2->items()->create(['plant_id' => $plant->id, 'quantity' => 1, 'unit_price' => 300, 'cost_price' => 100]);

        $order3 = Order::create([
            'customer_id' => $c3->id,
            'ordered_at' => '2026-12-11',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $order3->items()->create(['plant_id' => $plant->id, 'quantity' => 1, 'unit_price' => 300, 'cost_price' => 100]);

        $this->actingAs($user)->post('/deliveries', [
            'delivery_date' => '2026-12-14',
            'area' => 'Albay',
            'status' => 'scheduled',
            'order_ids' => [$order2->id, $order3->id],
        ]);
        $scheduledTrip = Delivery::where('status', 'scheduled')->firstOrFail();

        $this->actingAs($user)
            ->patch("/orders/{$order2->id}/status", [
                'status' => 'delivered',
                'record_delivery' => true,
                'delivery_date' => '2026-12-13',
                'area' => 'Albay',
                'driver_fee' => 150,
            ])
            ->assertSessionHas('success');

        $order2->refresh();
        $order3->refresh();
        $this->assertSame('delivered', $order2->status);
        $this->assertSame('2026-12-13', $order2->delivered_at);
        $this->assertNotSame($scheduledTrip->id, $order2->delivery_id);
        $this->assertSame('scheduled', $scheduledTrip->fresh()->status);
        $this->assertSame($scheduledTrip->id, $order3->delivery_id);

        // Now order3 is sole order on $scheduledTrip -> completing order3 completes $scheduledTrip directly
        $this->actingAs($user)
            ->patch("/orders/{$order3->id}/status", [
                'status' => 'delivered',
                'record_delivery' => true,
                'delivery_date' => '2026-12-14',
                'area' => 'Albay',
                'driver_fee' => 200,
            ])
            ->assertSessionHas('success');

        $this->assertSame($scheduledTrip->id, $order3->fresh()->delivery_id);
        $this->assertSame('completed', $scheduledTrip->fresh()->status);

        // 3. Nursery Pick-up mode (record_delivery: false) records delivered_at without creating a Delivery trip
        $pickupOrder = Order::create([
            'customer_id' => $c2->id,
            'ordered_at' => '2026-12-11',
            'status' => 'will_pickup',
            'price_type' => 'pickup',
        ]);
        $pickupOrder->items()->create(['plant_id' => $plant->id, 'quantity' => 1, 'unit_price' => 250, 'cost_price' => 100]);

        $tripCountBeforePickup = Delivery::count();

        $this->actingAs($user)
            ->patch("/orders/{$pickupOrder->id}/status", [
                'status' => 'delivered',
                'record_delivery' => false,
                'delivery_date' => '2026-12-15',
            ])
            ->assertSessionHas('success');

        $pickupOrder->refresh();
        $this->assertSame('delivered', $pickupOrder->status);
        $this->assertSame('2026-12-15', $pickupOrder->delivered_at);
        $this->assertNull($pickupOrder->delivery_id);
        $this->assertSame($tripCountBeforePickup, Delivery::count());
        $this->assertSame(0, $plant->fresh()->stock_quantity);
    }

    public function test_add_order_suggested_customers_are_sorted_by_most_recent_first(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);

        $olderAlpha = Customer::create([
            'first_name' => 'Ana',
            'last_name' => 'Alba',
            'lead_status' => 'new',
        ]);
        $newerZulu = Customer::create([
            'first_name' => 'Zara',
            'last_name' => 'Zulu',
            'lead_status' => 'new',
        ]);

        $this->actingAs($user)
            ->get('/orders')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('customers', 2)
                ->where('customers.0.id', $newerZulu->id)
                ->where('customers.1.id', $olderAlpha->id)
            );
    }

    public function test_switching_order_status_to_will_pickup_updates_price_type_to_pickup_and_reprices_items(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
        $class = Classification::create(['name' => 'Fruit Trees']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Guimaras Mango',
            'price' => 300,
            'pickup_price' => 240,
            'cost_price' => 100,
            'stock_quantity' => 10,
        ]);
        $customer = Customer::create([
            'first_name' => 'Mia',
            'last_name' => 'Santos',
            'lead_status' => 'converted',
        ]);

        $order = Order::create([
            'customer_id' => $customer->id,
            'ordered_at' => '2026-12-12',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $order->items()->create([
            'plant_id' => $plant->id,
            'quantity' => 2,
            'unit_price' => 290,
            'item_discount' => 10,
            'cost_price' => 100,
        ]);

        $this->actingAs($user)
            ->patch("/orders/{$order->id}/status", ['status' => 'will_pickup'])
            ->assertSessionHas('success');

        $order->refresh()->load('items');
        $this->assertSame('will_pickup', $order->status);
        $this->assertSame('pickup', $order->price_type);
        // Pickup price 240 minus item_discount 10 = 230
        $this->assertEquals(230.0, (float) $order->items[0]->unit_price);

        // FB Name displays as primary customer_name when customer has fb_name and empty real name
        $fbCustomer = Customer::create([
            'fb_name' => 'Bicol Plant Lover',
            'first_name' => '',
            'last_name' => '',
            'lead_status' => 'converted',
        ]);
        $fbOrder = Order::create([
            'customer_id' => $fbCustomer->id,
            'ordered_at' => '2026-12-12',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $fbOrder->items()->create(['plant_id' => $plant->id, 'quantity' => 1, 'unit_price' => 300, 'cost_price' => 100]);

        $this->actingAs($user)
            ->get('/orders')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.data.0.customer_name', 'Bicol Plant Lover')
                ->where('customers.0.name', 'Bicol Plant Lover')
            );
    }

    public function test_orders_page_resolves_new_order_customer_id_when_valid(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
        $customer = Customer::create([
            'fb_name' => 'Naga Gardener',
            'first_name' => '',
            'last_name' => '',
            'lead_status' => 'converted',
        ]);

        $this->actingAs($user)
            ->get("/orders?new_order_customer_id={$customer->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('initialOrderCustomerId', $customer->id)
            );

        $this->actingAs($user)
            ->get('/orders?new_order_customer_id=999999')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('initialOrderCustomerId', null)
            );
    }

    public function test_pickup_orders_support_two_personnel_with_independent_order_profit_commissions_across_app(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
        $class = Classification::create(['name' => 'Grafted']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Guimaras Mango',
            'price' => 300,
            'pickup_price' => 250,
            'cost_price' => 100,
            'stock_quantity' => 20,
        ]);
        $customer = Customer::create([
            'first_name' => 'Liza',
            'last_name' => 'Reyes',
            'address' => 'Albay, Guinobatan',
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

        // Duplicate personnel in both slots is rejected
        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'personnel_id' => $seller->id,
                'secondary_personnel_id' => $seller->id,
                'ordered_at' => '2026-12-14',
                'status' => 'will_pickup',
                'price_type' => 'pickup',
                'items' => [['plant_id' => $plant->id, 'quantity' => 4]],
            ])
            ->assertSessionHasErrors('secondary_personnel_id');

        // Create a Will Pickup order with 2 personnel -> pending earns 0 commission until picked up
        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'personnel_id' => $seller->id,
                'commission_rate' => 0.10,
                'secondary_personnel_id' => $attendant->id,
                'secondary_commission_rate' => 0.05,
                'ordered_at' => '2026-12-14',
                'status' => 'will_pickup',
                'price_type' => 'pickup',
                'items' => [['plant_id' => $plant->id, 'quantity' => 4]],
            ])
            ->assertSessionHas('success');

        $order = Order::firstOrFail();
        $this->assertSame($seller->id, $order->personnel_id);
        $this->assertSame($attendant->id, $order->secondary_personnel_id);
        $this->assertEquals(0.0, (float) $order->commission_amount);
        $this->assertEquals(0.0, (float) $order->secondary_commission_amount);

        // Complete as Nursery Pick-up -> net = 4 * 250 = 1000, cost = 400, order profit = 600
        // Seller (10%) = 60.00, Attendant (8% override on completion) = 48.00 -> total comm = 108.00, net profit = 492.00
        $this->actingAs($user)
            ->patch("/orders/{$order->id}/status", [
                'status' => 'delivered',
                'record_delivery' => false,
                'delivery_date' => '2026-12-14',
                'primary_personnel_id' => $seller->id,
                'primary_commission_rate' => 0.10,
                'secondary_personnel_id' => $attendant->id,
                'secondary_commission_rate' => 0.08,
            ])
            ->assertSessionHas('success');

        $order->refresh();
        $this->assertSame('delivered', $order->status);
        $this->assertEquals(60.0, (float) $order->commission_amount);
        $this->assertEquals(48.0, (float) $order->secondary_commission_amount);
        $this->assertEquals(108.0, $order->totalCommissionAmount());

        // Orders List reflects both staff members and net profit after both commissions
        $this->actingAs($user)
            ->get('/orders')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.data.0.personnel_name', 'Blanidel Tuazon')
                ->where('orders.data.0.secondary_personnel_name', 'Nena Cruz')
                ->where('orders.data.0.commission_amount', 60)
                ->where('orders.data.0.secondary_commission_amount', 48)
                ->where('orders.data.0.total_commission_amount', 108)
                ->where('orders.data.0.net_profit', 492)
            );

        // Personnel page credits both staff independently on full order profit (600)
        $this->actingAs($user)
            ->get('/personnel?date_from=2026-12-14&date_to=2026-12-14')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.total_assigned_orders', 1)
                ->where('summary.total_commissions', 108)
                ->where('personnel.0.full_name', 'Blanidel Tuazon')
                ->where('personnel.0.eligible_profit', 600)
                ->where('personnel.0.commission_total', 60)
                ->where('personnel.1.full_name', 'Nena Cruz')
                ->where('personnel.1.eligible_profit', 600)
                ->where('personnel.1.commission_total', 48)
            );

        // Dashboard reflects both commissions in KPIs and Top Personnel leaderboard
        $this->actingAs($user)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('analytics.kpis.total_commissions', 108)
                ->where('analytics.kpis.net_profit', 492)
                ->has('analytics.top_personnel', 2)
                ->where('analytics.top_personnel.0.full_name', 'Blanidel Tuazon')
                ->where('analytics.top_personnel.0.commission_total', 60)
                ->where('analytics.top_personnel.1.full_name', 'Nena Cruz')
                ->where('analytics.top_personnel.1.commission_total', 48)
            );

        // Reports reflects combined commissions in Sales summary and daily trend
        $this->actingAs($user)
            ->get('/reports?date_from=2026-12-14&date_to=2026-12-14')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.commissions', 108)
                ->where('summary.net_profit', 492)
                ->where('dailyTrend.0.profit', 492)
            );

        // Quick Entry supports 2 personnel on a pick-up order (including 0-item Will Pickup)
        $this->actingAs($user)
            ->postJson('/orders/quick-entry', [
                'full_name' => 'Walk-in Guest',
                'status' => 'will_pickup',
                'price_type' => 'pickup',
                'personnel_id' => $seller->id,
                'commission_rate' => 0.10,
                'secondary_personnel_id' => $attendant->id,
                'secondary_commission_rate' => 0.05,
                'items' => [],
            ])
            ->assertStatus(201)
            ->assertJsonPath('order.personnel_name', 'Blanidel Tuazon')
            ->assertJsonPath('order.secondary_personnel_name', 'Nena Cruz');

        // Reverting a delivered dual-staff pick-up order resets BOTH commissions to 0
        $this->actingAs($user)
            ->patch("/orders/{$order->id}/status", ['status' => 'will_pickup'])
            ->assertSessionHas('success');

        $order->refresh();
        $this->assertEquals(0.0, (float) $order->commission_amount);
        $this->assertEquals(0.0, (float) $order->secondary_commission_amount);
    }

    public function test_creating_or_editing_an_order_requires_a_sales_handler_in_pos_and_quick_entry(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
        $class = Classification::create(['name' => 'Grafted']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Calamansi',
            'price' => 150,
            'cost_price' => 60,
            'stock_quantity' => 20,
        ]);
        $customer = Customer::create([
            'first_name' => 'Mina',
            'last_name' => 'Santos',
            'lead_status' => 'converted',
        ]);
        $helper = Personnel::create([
            'first_name' => 'CJ',
            'last_name' => 'Tuazon',
            'role' => 'family_helper',
            'default_commission_rate' => 0.0,
            'status' => 'active',
        ]);

        // 1. Add Order without personnel_id is rejected
        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'ordered_at' => '2026-12-15',
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'items' => [['plant_id' => $plant->id, 'quantity' => 2]],
            ])
            ->assertSessionHasErrors('personnel_id');
        $this->assertSame(0, Order::count());

        // 2. Editing an older unassigned order without selecting a sales handler is also rejected
        $legacyOrder = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => null,
            'ordered_at' => '2026-11-01',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $legacyOrder->items()->create(['plant_id' => $plant->id, 'quantity' => 1, 'unit_price' => 150, 'cost_price' => 60]);

        $this->actingAs($user)
            ->put("/orders/{$legacyOrder->id}", [
                'customer_id' => $customer->id,
                'personnel_id' => null,
                'ordered_at' => '2026-11-01',
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'items' => [['plant_id' => $plant->id, 'quantity' => 2]],
            ])
            ->assertSessionHasErrors('personnel_id');

        // 3. Any active staff member (including family_helper) can be assigned to save the edit
        $this->actingAs($user)
            ->put("/orders/{$legacyOrder->id}", [
                'customer_id' => $customer->id,
                'personnel_id' => $helper->id,
                'ordered_at' => '2026-11-01',
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'items' => [['plant_id' => $plant->id, 'quantity' => 2]],
            ])
            ->assertSessionHas('success');
        $this->assertSame($helper->id, $legacyOrder->fresh()->personnel_id);

        // 4. Quick Entry creating an order (with items or will_pickup) without personnel_id returns 422
        $this->actingAs($user)
            ->postJson('/orders/quick-entry', [
                'full_name' => 'Lino Cruz',
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'items' => [['plant_id' => $plant->id, 'quantity' => 1]],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('personnel_id');

        $this->actingAs($user)
            ->postJson('/orders/quick-entry', [
                'full_name' => 'Lino Cruz',
                'status' => 'will_pickup',
                'price_type' => 'pickup',
                'items' => [],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('personnel_id');

        // 5. Quick Entry customer-only mode (no order created) still succeeds without personnel_id
        $this->actingAs($user)
            ->postJson('/orders/quick-entry', [
                'full_name' => 'Lino Cruz',
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'items' => [],
            ])
            ->assertStatus(201)
            ->assertJsonPath('mode', 'customer_only');
    }

    public function test_primary_commission_rate_defaults_to_point_one_when_omitted_for_zero_rate_staff(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
        $class = Classification::create(['name' => 'Fruit']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Rambutan',
            'price' => 200,
            'cost_price' => 80,
            'stock_quantity' => 20,
        ]);
        $customer = Customer::create([
            'first_name' => 'Rosa',
            'last_name' => 'Diaz',
            'lead_status' => 'converted',
        ]);
        $helper = Personnel::create([
            'first_name' => 'CJ',
            'last_name' => 'Tuazon',
            'role' => 'family_helper',
            'default_commission_rate' => 0.0,
            'status' => 'active',
        ]);
        $seller = Personnel::create([
            'first_name' => 'Blanidel',
            'last_name' => 'Tuazon',
            'role' => 'sales_handler',
            'default_commission_rate' => 0.15,
            'status' => 'active',
        ]);

        // 1. POST /orders with family_helper (default 0.0) and omitted commission_rate -> 0.10
        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'personnel_id' => $helper->id,
                'ordered_at' => '2026-12-24',
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'items' => [['plant_id' => $plant->id, 'quantity' => 1]],
            ])
            ->assertSessionHas('success');
        $order1 = Order::orderByDesc('id')->firstOrFail();
        $this->assertEquals(0.10, (float) $order1->commission_rate);

        // 2. POST /orders/quick-entry with family_helper (default 0.0) and null commission_rate -> 0.10
        $this->actingAs($user)
            ->postJson('/orders/quick-entry', [
                'customer_id' => $customer->id,
                'personnel_id' => $helper->id,
                'commission_rate' => null,
                'ordered_at' => '2026-12-24',
                'status' => 'will_pickup',
                'price_type' => 'pickup',
                'confirm_duplicate_order' => true,
                'items' => [['plant_id' => $plant->id, 'quantity' => 1]],
            ])
            ->assertStatus(201)
            ->assertJsonPath('order.commission_rate', 0.1);

        // 3. Explicit commission_rate => 0 is respected when manually overridden
        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'personnel_id' => $helper->id,
                'commission_rate' => 0,
                'ordered_at' => '2026-12-24',
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'confirm_duplicate_order' => true,
                'items' => [['plant_id' => $plant->id, 'quantity' => 2]],
            ])
            ->assertSessionHas('success');
        $order3 = Order::orderByDesc('id')->firstOrFail();
        $this->assertEquals(0.0, (float) $order3->commission_rate);

        // 4. Sales handler with positive default rate (0.15) keeps 0.15 when commission_rate is omitted
        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'personnel_id' => $seller->id,
                'ordered_at' => '2026-12-24',
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'confirm_duplicate_order' => true,
                'items' => [['plant_id' => $plant->id, 'quantity' => 3]],
            ])
            ->assertSessionHas('success');
        $order4 = Order::orderByDesc('id')->firstOrFail();
        $this->assertEquals(0.15, (float) $order4->commission_rate);
    }

    public function test_freebie_order_items_charge_zero_deduct_fifo_stock_reduce_profit_and_allow_same_plant_paid_and_freebie(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);
        $class = Classification::create(['name' => 'Citrus']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Calamansi XL Fruiting',
            'size' => 'XL',
            'price' => 200,
            'pickup_price' => 180,
            'cost_price' => 100,
            'stock_quantity' => 20,
        ]);
        $customer = Customer::create([
            'first_name' => 'Jason',
            'last_name' => 'Oraa',
            'contact_no' => '09171112222',
            'address' => 'Albay, Daraga',
            'lead_status' => 'converted',
        ]);
        $staff = Personnel::create([
            'first_name' => 'Blanidel',
            'last_name' => 'Tuazon',
            'role' => 'sales_handler',
            'default_commission_rate' => 0.10,
            'status' => 'active',
        ]);

        // 1. Delivered order with 10 paid + 1 freebie of the SAME plant (send fake unit_price/discount on freebie to prove backend forces 0)
        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'personnel_id' => $staff->id,
                'ordered_at' => '2026-12-27',
                'status' => 'delivered',
                'price_type' => 'retail',
                'commission_rate' => 0.10,
                'items' => [
                    ['plant_id' => $plant->id, 'quantity' => 10, 'unit_price' => 200, 'item_discount' => 0, 'is_freebie' => false],
                    ['plant_id' => $plant->id, 'quantity' => 1, 'unit_price' => 200, 'item_discount' => 10, 'is_freebie' => true],
                ],
            ])
            ->assertSessionHas('success');

        $order = Order::with('items')->firstOrFail();
        $this->assertCount(2, $order->items);
        $this->assertSame(9, $plant->fresh()->stock_quantity);

        $paidItem = $order->items->firstWhere('is_freebie', false);
        $freeItem = $order->items->firstWhere('is_freebie', true);
        $this->assertNotNull($paidItem);
        $this->assertNotNull($freeItem);
        $this->assertEquals(200.0, (float) $paidItem->unit_price);
        $this->assertEquals(0.0, (float) $freeItem->unit_price);
        $this->assertEquals(0.0, (float) $freeItem->item_discount);
        $this->assertEquals(100.0, (float) $freeItem->cost_price);

        // Revenue = 10 * 200 = 2000; Cost = 11 * 100 = 1100; Gross profit = 900; Commission (10%) = 90; Net profit = 810
        $this->assertEquals(90.0, (float) $order->commission_amount);

        // 2. GET /orders returns both rows with is_freebie flags and accurate totals
        $this->actingAs($user)
            ->get('/orders')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Index')
                ->where('orders.data.0.gross_total', 2000)
                ->where('orders.data.0.net_total', 2000)
                ->where('orders.data.0.total_cost', 1100)
                ->where('orders.data.0.net_profit', 810)
                ->has('orders.data.0.items', 2)
                ->where('orders.data.0.items.0.is_freebie', false)
                ->where('orders.data.0.items.1.is_freebie', true)
            );

        // 3. Telegram formatter clearly labels the freebie row
        $telegramText = app(\App\Services\TelegramNotificationService::class)->formatOrderMessage($order, 'Albay');
        $this->assertStringContainsString('FREEBIE', $telegramText);

        // 4. Changing a pending order with a freebie to will_pickup updates paid row to pickup_price while keeping freebie at 0.00
        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'personnel_id' => $staff->id,
                'ordered_at' => '2026-12-27',
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'confirm_duplicate_order' => true,
                'items' => [
                    ['plant_id' => $plant->id, 'quantity' => 2, 'unit_price' => 200, 'is_freebie' => false],
                    ['plant_id' => $plant->id, 'quantity' => 1, 'unit_price' => 200, 'is_freebie' => true],
                ],
            ])
            ->assertSessionHas('success');

        $pendingOrder = Order::orderByDesc('id')->firstOrFail();
        $this->actingAs($user)
            ->patch("/orders/{$pendingOrder->id}/status", ['status' => 'will_pickup'])
            ->assertSessionHas('success');

        $pendingOrder->refresh()->load('items');
        $this->assertEquals(180.0, (float) $pendingOrder->items->firstWhere('is_freebie', false)->unit_price);
        $this->assertEquals(0.0, (float) $pendingOrder->items->firstWhere('is_freebie', true)->unit_price);

        // 5. Quick Entry supports is_freebie and returns is_freebie in JSON
        $this->actingAs($user)
            ->postJson('/orders/quick-entry', [
                'customer_id' => $customer->id,
                'personnel_id' => $staff->id,
                'ordered_at' => '2026-12-27',
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'confirm_duplicate_order' => true,
                'items' => [
                    ['plant_id' => $plant->id, 'quantity' => 3, 'unit_price' => 200, 'is_freebie' => false],
                    ['plant_id' => $plant->id, 'quantity' => 1, 'unit_price' => 0, 'is_freebie' => true],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('order.net_total', 600)
            ->assertJsonPath('order.total_cost', 400)
            ->assertJsonPath('order.items.0.is_freebie', false)
            ->assertJsonPath('order.items.1.is_freebie', true)
            ->assertJsonPath('order.items.1.plant_size', 'XL');
    }
}

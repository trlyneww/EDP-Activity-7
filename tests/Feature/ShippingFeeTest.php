<?php

namespace Tests\Feature;

use App\Models\Classification;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\ExportHistory;
use App\Models\Order;
use App\Models\Personnel;
use App\Models\Plant;
use App\Models\User;
use App\Services\DeliveryService;
use App\Services\TelegramNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ShippingFeeTest extends TestCase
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

    public function test_order_shipping_fee_updates_revenue_profit_commission_edit_and_telegram(): void
    {
        $user = $this->createUser();
        $cat = Classification::create(['name' => 'Fruit Trees']);
        $plant = Plant::create([
            'classification_id' => $cat->id,
            'name' => 'Mango',
            'price' => 250,
            'cost_price' => 100,
            'stock_quantity' => 20,
        ]);
        $customer = Customer::create([
            'first_name' => 'Ana',
            'last_name' => 'Reyes',
            'address' => 'Albay, Legazpi',
            'lead_status' => 'converted',
        ]);
        $staff = Personnel::create([
            'first_name' => 'Liza',
            'last_name' => 'Cruz',
            'role' => 'sales_handler',
            'default_commission_rate' => 0.10,
            'status' => 'active',
        ]);

        // 1. Create pending order with shipping_fee = 150
        // Plant gross = 2 * 250 = 500, discount = 50 -> plant net = 450 + 150 shipping = 600 net_total
        // Cost = 2 * 100 = 200; pending commission = 0; net_profit = 400
        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'personnel_id' => $staff->id,
                'ordered_at' => '2026-12-17',
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'order_discount' => 50,
                'shipping_fee' => 150,
                'commission_rate' => 0.10,
                'items' => [
                    ['plant_id' => $plant->id, 'quantity' => 2, 'unit_price' => 250, 'item_discount' => 0],
                ],
            ])
            ->assertSessionHas('success');

        $order = Order::firstOrFail();
        $this->assertSame(150.0, (float) $order->shipping_fee);
        $this->assertSame(0.0, (float) $order->commission_amount);

        $this->actingAs($user)
            ->get('/orders')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.data.0.shipping_fee', 150)
                ->where('orders.data.0.net_total', 600)
                ->where('orders.data.0.net_profit', 400)
            );

        // Telegram formatting includes shipping fee and total
        $tgMessage = app(TelegramNotificationService::class)->formatOrderMessage(
            $order->fresh(['customer', 'personnel', 'secondaryPersonnel', 'items.plant']),
            'Albay',
        );
        $this->assertStringContainsString('Shipping Fee: +₱150.00', $tgMessage);
        $this->assertStringContainsString('Total: ₱600.00', $tgMessage);

        // 2. Mark delivered via nursery pickup -> order profit = 600 - 200 = 400; 10% commission = 40
        $this->actingAs($user)
            ->patch("/orders/{$order->id}/status", [
                'status' => 'delivered',
                'delivered_at' => '2026-12-17',
                'primary_personnel_id' => $staff->id,
                'primary_commission_rate' => 0.10,
            ])
            ->assertSessionHas('success');

        $order->refresh();
        $this->assertSame(40.0, (float) $order->commission_amount);

        // 3. Edit shipping_fee to 250 while delivered -> net_total = 700, order_profit = 500, commission = 50, net_profit = 450
        $this->actingAs($user)
            ->put("/orders/{$order->id}", [
                'customer_id' => $customer->id,
                'personnel_id' => $staff->id,
                'ordered_at' => '2026-12-17',
                'status' => 'delivered',
                'price_type' => 'retail',
                'order_discount' => 50,
                'shipping_fee' => 250,
                'commission_rate' => 0.10,
                'items' => [
                    ['plant_id' => $plant->id, 'quantity' => 2, 'unit_price' => 250, 'item_discount' => 0],
                ],
            ])
            ->assertSessionHas('success');

        $order->refresh();
        $this->assertSame(250.0, (float) $order->shipping_fee);
        $this->assertSame(50.0, (float) $order->commission_amount);

        $this->actingAs($user)
            ->get('/orders')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.data.0.shipping_fee', 250)
                ->where('orders.data.0.net_total', 700)
                ->where('orders.data.0.net_profit', 450)
            );
    }

    public function test_quick_entry_supports_optional_shipping_fee_and_defaults_to_zero(): void
    {
        $user = $this->createUser();
        $cat = Classification::create(['name' => 'Grafted']);
        $plant = Plant::create([
            'classification_id' => $cat->id,
            'name' => 'Calamansi',
            'price' => 200,
            'cost_price' => 80,
            'stock_quantity' => 15,
        ]);
        $staff = Personnel::create([
            'first_name' => 'Bea',
            'last_name' => 'Santos',
            'role' => 'sales_handler',
            'default_commission_rate' => 0.10,
            'status' => 'active',
        ]);

        // With shipping_fee = 100 and status = delivered: gross = 400, net = 500, cost = 160, profit before comm = 340, comm = 34, net_profit = 306
        $res1 = $this->actingAs($user)->postJson('/orders/quick-entry', [
            'full_name' => 'Carla Diaz',
            'address' => 'Albay, Daraga',
            'ordered_at' => '2026-12-17',
            'status' => 'delivered',
            'price_type' => 'retail',
            'shipping_fee' => 100,
            'personnel_id' => $staff->id,
            'items' => [
                ['plant_id' => $plant->id, 'quantity' => 2, 'unit_price' => 200],
            ],
        ]);

        $res1->assertStatus(201)
            ->assertJsonPath('order.shipping_fee', 100)
            ->assertJsonPath('order.net_total', 500)
            ->assertJsonPath('order.commission_amount', 34)
            ->assertJsonPath('order.net_profit', 306);

        // Omitting shipping_fee defaults cleanly to 0
        $res2 = $this->actingAs($user)->postJson('/orders/quick-entry', [
            'full_name' => 'Dante Sol',
            'address' => 'Sorsogon, Gubat',
            'ordered_at' => '2026-12-17',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
            'personnel_id' => $staff->id,
            'items' => [
                ['plant_id' => $plant->id, 'quantity' => 1, 'unit_price' => 200],
            ],
        ]);

        $res2->assertStatus(201)
            ->assertJsonPath('order.shipping_fee', 0)
            ->assertJsonPath('order.net_total', 200);
    }

    public function test_partial_delivery_bulk_delivery_dashboard_reports_customers_and_personnel_include_shipping_fee(): void
    {
        $user = $this->createUser();
        $cat = Classification::create(['name' => 'Trees']);
        $plant = Plant::create([
            'classification_id' => $cat->id,
            'name' => 'Rambutan',
            'price' => 300,
            'cost_price' => 100,
            'stock_quantity' => 20,
        ]);
        $customer = Customer::create([
            'first_name' => 'Marco',
            'last_name' => 'Vega',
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

        // Order: 2 * 300 = 600 gross, 100 shipping_fee -> 700 net_total, 200 cost
        $order = Order::create([
            'customer_id' => $customer->id,
            'personnel_id' => $handler->id,
            'ordered_at' => '2026-12-17',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
            'order_discount' => 0,
            'shipping_fee' => 100,
            'commission_rate' => 0.10,
        ]);
        $item = $order->items()->create([
            'plant_id' => $plant->id,
            'quantity' => 2,
            'unit_price' => 300,
            'cost_price' => 100,
        ]);

        // Schedule bulk trip and complete partial delivery of 1 of 2 units (50% of gross -> 50% of shipping = 50)
        $this->actingAs($user)->post('/deliveries', [
            'delivery_date' => '2026-12-17',
            'area' => 'Albay',
            'status' => 'scheduled',
            'order_ids' => [$order->id],
        ])->assertRedirect('/orders?tab=deliveries');

        $delivery = Delivery::firstOrFail();

        $this->actingAs($user)->post("/deliveries/{$delivery->id}/complete", [
            'delivery_date' => '2026-12-17',
            'driver_fee' => 0,
            'other_expenses' => 0,
            'delivered_items' => [
                ['order_item_id' => $item->id, 'quantity' => 1],
            ],
        ])->assertRedirect('/orders?tab=deliveries');

        $order->refresh();
        // Realized: 300 plant + 50 shipping = 350 revenue; 100 cost -> 250 profit -> 10% commission = 25
        $this->assertSame('partially_delivered', $order->status);
        $this->assertSame(25.0, (float) $order->commission_amount);

        // Bulk delivery list & revenue sheet: plant table stays plant-level (300), shipping = 50, trip total_revenue = 350, trip profit = 250
        $trips = app(DeliveryService::class)->listDeliveries();
        $this->assertCount(1, $trips);
        $this->assertSame(300.0, $trips[0]['revenue_sheet_totals']['total_sales']);
        $this->assertSame(50.0, $trips[0]['revenue_sheet_totals']['total_shipping_fees']);
        $this->assertSame(350.0, $trips[0]['total_revenue']);
        $this->assertSame(250.0, $trips[0]['total_profit']);

        // Dashboard reflects realized 350 net_revenue, 50 total_shipping_fees, 25 commission, 225 net_profit
        $this->actingAs($user)
            ->get('/')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('analytics.kpis.gross_revenue', 300)
                ->where('analytics.kpis.total_shipping_fees', 50)
                ->where('analytics.kpis.net_revenue', 350)
                ->where('analytics.kpis.total_commissions', 25)
                ->where('analytics.kpis.net_profit', 225)
            );

        // Reports reflects realized 350 net_revenue, 50 shipping_fees, 225 net_profit
        $this->actingAs($user)
            ->get('/reports?date_from=2026-12-17&date_to=2026-12-17')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.gross_revenue', 300)
                ->where('summary.shipping_fees', 50)
                ->where('summary.net_revenue', 350)
                ->where('summary.net_profit', 225)
                ->where('dailyTrend.0.revenue', 350)
                ->where('dailyTrend.0.profit', 225)
                ->where('topCustomers.0.total_spent', 350)
            );

        // Complete remaining 1 unit via fulfillment -> order becomes delivered, full 100 shipping realized (700 net, 200 cost, 500 profit, 50 comm)
        $this->actingAs($user)
            ->patch("/orders/{$order->id}/fulfillment", [
                'items' => [
                    ['order_item_id' => $item->id, 'delivered_quantity' => 2],
                ],
            ])
            ->assertSessionHas('success');

        $order->refresh();
        $this->assertSame('delivered', $order->status);
        $this->assertSame(50.0, (float) $order->commission_amount);

        // Customers index & detail include shipping_fee in total_spent and order net_total
        $this->actingAs($user)
            ->get('/customers')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('customers.data.0.total_spent', 700)
            );

        $this->actingAs($user)
            ->getJson("/customers/{$customer->id}")
            ->assertStatus(200)
            ->assertJsonPath('orders.0.shipping_fee', 100)
            ->assertJsonPath('orders.0.net_total', 700);

        // Personnel index & detail include shipping_fee in net_sales, eligible_profit, commission_total, and invoice_order
        $this->actingAs($user)
            ->get('/personnel')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('personnel.0.net_sales', 700)
                ->where('personnel.0.eligible_profit', 500)
                ->where('personnel.0.commission_total', 50)
            );

        $this->actingAs($user)
            ->get("/personnel/{$handler->id}")
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('commissionHistory.0.net_total', 700)
                ->where('commissionHistory.0.order_profit', 500)
                ->where('commissionHistory.0.commission_amount', 50)
                ->where('commissionHistory.0.invoice_order.shipping_fee', 100)
                ->where('commissionHistory.0.invoice_order.net_total', 700)
            );

        // Sales Transactions CSV includes Shipping Fee column
        $this->actingAs($user)
            ->post('/reports/export', ['report_type' => 'Sales Transactions Report'])
            ->assertSessionHas('success');

        $export = ExportHistory::where('report_type', 'Sales Transactions Report')->orderByDesc('id')->firstOrFail();
        $csv = $this->actingAs($user)
            ->get("/reports/exports/{$export->id}/download")
            ->assertStatus(200)
            ->getContent();

        $this->assertStringContainsString('Shipping Fee', $csv);
        $this->assertStringContainsString(',100,700,50', $csv);
    }
}

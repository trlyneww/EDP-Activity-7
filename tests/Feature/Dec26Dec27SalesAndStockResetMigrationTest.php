<?php

namespace Tests\Feature;

use App\Models\Classification;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\DeliveryOrderItem;
use App\Models\DeliverySourcingItem;
use App\Models\Expense;
use App\Models\InventoryStockLot;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Personnel;
use App\Models\Plant;
use App\Models\Supplier;
use App\Models\User;
use App\Services\DashboardService;
use App\Services\DeliveryService;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Dec26Dec27SalesAndStockResetMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_records_sales_trips_expenses_sourcing_and_resets_stocks_idempotently(): void
    {
        User::factory()->create(['username' => 'admin']);

        $grafted = Classification::firstOrCreate(['name' => 'Grafted']);
        $seedlings = Classification::firstOrCreate(['name' => 'Seedlings']);
        $budded = Classification::firstOrCreate(['name' => 'Budded']);
        $rooted = Classification::firstOrCreate(['name' => 'Rooted']);
        $coconut = Classification::firstOrCreate(['name' => 'Dwarf Coconut']);

        $plantsData = [
            ['Calamansi XL Fruiting', 'XL', 200, 75, 100, $budded],
            ['Calamansi M', 'Medium', 80, 50, 0, $budded],
            ['Grafted Pili XL', 'XL', 300, 150, 16, $grafted],
            ['Grafted Pili', 'Medium', 200, 80, 52, $grafted],
            ['Chico XL', 'XL', 300, 95, 0, $grafted],
            ['Chico', 'Medium', 200, 65, 20, $grafted],
            ['Kasoy XL', 'XL', 250, 90, 10, $seedlings],
            ['Macopa XL', 'XL', 250, 80, 5, $grafted],
            ['Pomegranate', 'Medium', 250, 60, 0, $seedlings],
            ['Pomegranate (XL)', 'XL', 280, 90, 0, $seedlings],
            ['Ponkan', 'Medium', 300, 70, 5, $grafted],
            ['Kiat-kiat XL', 'XL', 250, 80, 3, $budded],
            ['Red Guava', 'Medium', 180, 50, 17, $seedlings],
            ['Giant Duhat', 'Medium', 200, 50, 0, $grafted],
            ['Atis', 'Medium', 200, 45, 2, $seedlings],
            ['Sampalok', 'Medium', 200, 45, 7, $seedlings],
            ['Dalandan', 'Medium', 180, 50, 17, $grafted],
            ['Pomelo Davao', 'Medium', 200, 45, 14, $grafted],
            ['Guapple', 'Medium', 180, 45, 5, $seedlings],
            ['Guimaras Mango XL', 'XL', 300, 120, 5, $grafted],
            ['Guimaras Mango', 'Medium', 200, 75, 3, $grafted],
            ['Lanzones', 'Medium', 200, 90, 27, $grafted],
            ['Kamias', 'Medium', 180, 45, 4, $grafted],
            ['Madre de Agua Rooted', 'Medium', 100, 50, 0, $rooted],
            ['Durian', 'Medium', 250, 95, 9, $grafted],
            ['Latexless Langka', 'Medium', 200, 60, 1, $grafted],
            ['Paminta', 'Medium', 150, 60, 6, $rooted],
            ['Bangkok Santol XL', 'XL', 250, 105, 4, $grafted],
            // Plants sourced / ordered on Dec 26–27 that should end at 0
            ['Tacunan', 'Medium', 200, 120, 10, $coconut],
            ['Marang', 'Medium', 200, 50, 9, $seedlings],
            ['Pine Tree (3ft)', 'Medium', 400, 200, 5, $seedlings],
            ['Rambutan', 'Medium', 200, 60, 6, $grafted],
            ['Avocado Cardinal', 'Medium', 200, 90, 0, $grafted],
            ['Avocado Seedless XL', 'XL', 370, 220, 0, $grafted],
            ['Apple Mango', 'Medium', 350, 180, 0, $grafted],
            ['King Mango', 'Medium', 350, 180, 0, $grafted],
            ['Eviarc Langka', 'Medium', 370, 250, 0, $grafted],
            ['Guyabano', 'Small', 50, 20, 0, $seedlings],
            ['Rooted Mulberry', 'Medium', 180, 50, 0, $rooted],
            ['Longgan', 'Medium', 350, 180, 0, $seedlings],
            ['Golden Dwarf Coconut', 'Medium', 280, 150, 3, $coconut],
            ['Macapuno', 'Medium', 280, 150, 2, $coconut],
            ['Mangosteen', 'Small', 380, 150, 1, $grafted],
            ['Siniguelas', 'XL', 350, 150, 1, $rooted],
        ];

        $plants = [];
        foreach ($plantsData as [$name, $size, $price, $cost, $stock, $classification]) {
            $p = Plant::create([
                'classification_id' => $classification->id,
                'name' => $name,
                'size' => $size,
                'price' => $price,
                'cost_price' => $cost,
                'stock_quantity' => $stock,
            ]);
            $plants[$name] = $p;

            if ($stock > 0) {
                InventoryStockLot::create([
                    'plant_id' => $p->id,
                    'source_label' => 'Physical Count (Dec 24)',
                    'received_at' => '2026-12-24',
                    'initial_qty' => $stock,
                    'remaining_qty' => $stock,
                    'unit_cost' => $cost,
                ]);
            }
        }

        Supplier::create(['name' => 'Ate BB', 'status' => 'active']);
        Supplier::create(['name' => 'Mama', 'status' => 'active']);
        Supplier::create(['name' => "Alexi's Plant Nursery", 'status' => 'active']);

        $blanidel = Personnel::create([
            'first_name' => 'Blanidel',
            'last_name' => 'Tuazon',
            'role' => 'sales_handler',
            'status' => 'active',
            'default_commission_rate' => 0.10,
            'default_trip_fee' => 0,
        ]);
        $cj = Personnel::create([
            'first_name' => 'CJ',
            'last_name' => 'Tuazon',
            'role' => 'family_helper',
            'status' => 'active',
            'default_commission_rate' => 0.00,
            'default_trip_fee' => 0,
        ]);
        $kuyaOrgo = Personnel::create([
            'first_name' => 'Kuya',
            'last_name' => 'Orgo',
            'role' => 'driver',
            'status' => 'active',
            'default_commission_rate' => 0.00,
            'default_trip_fee' => 1000,
        ]);

        $dekx = Customer::create(['first_name' => 'Dekx', 'last_name' => 'Nolyab', 'address' => 'Camarines Sur, Nabua, Lourdes Young']);
        $gerry = Customer::create(['first_name' => '', 'last_name' => '', 'fb_name' => 'Gerry Abaluna', 'address' => 'Camarines Sur, Buhi']);
        $papachit = Customer::create(['first_name' => 'Papachit', 'last_name' => 'Celorico', 'address' => 'Camarines Sur, Buhi, San Roque']);
        $magnolia = Customer::create(['first_name' => '', 'last_name' => '', 'fb_name' => 'Magnolia Alice Carr', 'address' => 'Camarines Sur, Naga City']);
        $erks = Customer::create(['first_name' => '', 'last_name' => '', 'fb_name' => 'Er Ks', 'address' => 'Camarines Sur, Pasacao, Quitang']);
        $maureen = Customer::create(['first_name' => '', 'last_name' => '', 'fb_name' => 'Maureen Delustre', 'address' => 'Camarines Sur, Bula']);
        $jason = Customer::create(['first_name' => 'Jason', 'last_name' => 'Oraa', 'address' => 'Albay, Jovellar']);

        // Existing Dec 26 pending orders
        $dekxOrder = Order::create([
            'customer_id' => $dekx->id, 'personnel_id' => $cj->id, 'ordered_at' => '2026-12-24',
            'status' => 'waiting_delivery', 'price_type' => 'retail', 'commission_rate' => 0.10,
        ]);
        OrderItem::create(['order_id' => $dekxOrder->id, 'plant_id' => $plants['King Mango']->id, 'quantity' => 1, 'unit_price' => 350, 'cost_price' => 180]);
        OrderItem::create(['order_id' => $dekxOrder->id, 'plant_id' => $plants['Tacunan']->id, 'quantity' => 3, 'unit_price' => 200, 'cost_price' => 120]);
        OrderItem::create(['order_id' => $dekxOrder->id, 'plant_id' => $plants['Chico']->id, 'quantity' => 2, 'unit_price' => 250, 'cost_price' => 65]);
        OrderItem::create(['order_id' => $dekxOrder->id, 'plant_id' => $plants['Avocado Cardinal']->id, 'quantity' => 2, 'unit_price' => 200, 'cost_price' => 90]);

        $gerryOrder = Order::create([
            'customer_id' => $gerry->id, 'personnel_id' => $cj->id, 'ordered_at' => '2026-12-24',
            'status' => 'waiting_delivery', 'price_type' => 'retail', 'commission_rate' => 0.10,
        ]);
        OrderItem::create(['order_id' => $gerryOrder->id, 'plant_id' => $plants['Avocado Cardinal']->id, 'quantity' => 3, 'unit_price' => 250, 'cost_price' => 90]);
        OrderItem::create(['order_id' => $gerryOrder->id, 'plant_id' => $plants['Apple Mango']->id, 'quantity' => 6, 'unit_price' => 350, 'cost_price' => 180]);
        OrderItem::create(['order_id' => $gerryOrder->id, 'plant_id' => $plants['Eviarc Langka']->id, 'quantity' => 2, 'unit_price' => 370, 'cost_price' => 250]);
        OrderItem::create(['order_id' => $gerryOrder->id, 'plant_id' => $plants['Avocado Seedless XL']->id, 'quantity' => 3, 'unit_price' => 370, 'cost_price' => 220]);
        OrderItem::create(['order_id' => $gerryOrder->id, 'plant_id' => $plants['King Mango']->id, 'quantity' => 2, 'unit_price' => 350, 'cost_price' => 180]);

        $papachitOrder = Order::create([
            'customer_id' => $papachit->id, 'personnel_id' => $cj->id, 'ordered_at' => '2026-10-21',
            'status' => 'waiting_delivery', 'price_type' => 'retail', 'commission_rate' => 0.10,
        ]);
        OrderItem::create(['order_id' => $papachitOrder->id, 'plant_id' => $plants['Dalandan']->id, 'quantity' => 5, 'unit_price' => 180, 'cost_price' => 50]);
        OrderItem::create(['order_id' => $papachitOrder->id, 'plant_id' => $plants['Calamansi XL Fruiting']->id, 'quantity' => 2, 'unit_price' => 200, 'cost_price' => 75]);
        OrderItem::create(['order_id' => $papachitOrder->id, 'plant_id' => $plants['Pomelo Davao']->id, 'quantity' => 2, 'unit_price' => 200, 'cost_price' => 45]);

        $magnoliaOrder = Order::create([
            'customer_id' => $magnolia->id, 'personnel_id' => $blanidel->id, 'ordered_at' => '2026-12-24',
            'status' => 'waiting_delivery', 'price_type' => 'retail', 'commission_rate' => 0.10,
        ]);
        OrderItem::create(['order_id' => $magnoliaOrder->id, 'plant_id' => $plants['Chico XL']->id, 'quantity' => 2, 'unit_price' => 300, 'cost_price' => 95]);
        OrderItem::create(['order_id' => $magnoliaOrder->id, 'plant_id' => $plants['Rambutan']->id, 'quantity' => 2, 'unit_price' => 170, 'item_discount' => 30, 'cost_price' => 60]);
        OrderItem::create(['order_id' => $magnoliaOrder->id, 'plant_id' => $plants['Guyabano']->id, 'quantity' => 2, 'unit_price' => 100, 'cost_price' => 20]);
        OrderItem::create(['order_id' => $magnoliaOrder->id, 'plant_id' => $plants['Pomelo Davao']->id, 'quantity' => 2, 'unit_price' => 200, 'cost_price' => 45]);
        OrderItem::create(['order_id' => $magnoliaOrder->id, 'plant_id' => $plants['Avocado Cardinal']->id, 'quantity' => 1, 'unit_price' => 300, 'cost_price' => 90]);
        OrderItem::create(['order_id' => $magnoliaOrder->id, 'plant_id' => $plants['Lanzones']->id, 'quantity' => 2, 'unit_price' => 220, 'cost_price' => 90]);
        OrderItem::create(['order_id' => $magnoliaOrder->id, 'plant_id' => $plants['Rooted Mulberry']->id, 'quantity' => 2, 'unit_price' => 180, 'cost_price' => 50]);
        OrderItem::create(['order_id' => $magnoliaOrder->id, 'plant_id' => $plants['King Mango']->id, 'quantity' => 2, 'unit_price' => 300, 'cost_price' => 180]);

        $erksOrder = Order::create([
            'customer_id' => $erks->id, 'personnel_id' => $cj->id, 'ordered_at' => '2026-12-24',
            'status' => 'waiting_delivery', 'price_type' => 'retail', 'commission_rate' => 0.10,
        ]);
        OrderItem::create(['order_id' => $erksOrder->id, 'plant_id' => $plants['Calamansi M']->id, 'quantity' => 30, 'unit_price' => 70, 'item_discount' => 10, 'cost_price' => 50]);
        OrderItem::create(['order_id' => $erksOrder->id, 'plant_id' => $plants['Rambutan']->id, 'quantity' => 3, 'unit_price' => 200, 'cost_price' => 60]);
        OrderItem::create(['order_id' => $erksOrder->id, 'plant_id' => $plants['Lanzones']->id, 'quantity' => 3, 'unit_price' => 220, 'cost_price' => 90]);
        OrderItem::create(['order_id' => $erksOrder->id, 'plant_id' => $plants['Grafted Pili']->id, 'quantity' => 3, 'unit_price' => 200, 'cost_price' => 80]);

        // Maureen existing pick-up order
        $maureenOrder = Order::create([
            'customer_id' => $maureen->id,
            'personnel_id' => $cj->id,
            'secondary_personnel_id' => $blanidel->id,
            'ordered_at' => '2026-12-12',
            'status' => 'will_pickup',
            'price_type' => 'pickup',
            'commission_rate' => 0.10,
            'secondary_commission_rate' => 0.10,
        ]);
        OrderItem::create(['order_id' => $maureenOrder->id, 'plant_id' => $plants['Longgan']->id, 'quantity' => 1, 'unit_price' => 300, 'cost_price' => 180]);
        OrderItem::create(['order_id' => $maureenOrder->id, 'plant_id' => $plants['Pomegranate (XL)']->id, 'quantity' => 1, 'unit_price' => 250, 'cost_price' => 90]);
        OrderItem::create(['order_id' => $maureenOrder->id, 'plant_id' => $plants['Paminta']->id, 'quantity' => 1, 'unit_price' => 80, 'cost_price' => 60]);

        // Empty legacy order for Jason Oraa (must NOT be altered)
        $jasonLegacyOrder = Order::create([
            'customer_id' => $jason->id, 'ordered_at' => '2026-09-24', 'status' => 'will_pickup', 'price_type' => 'retail',
        ]);

        // Run migration TWICE to verify full idempotency
        $migration = require database_path('migrations/2026_12_27_000005_record_dec26_dec27_sales_and_reset_stocks.php');
        $migration->up();
        $migration->up();

        // Dec 26 delivery trip assertions
        $this->assertSame(2, Delivery::count());
        $dec26 = Delivery::where('delivery_date', '2026-12-26')->firstOrFail();
        $this->assertSame('Camarines Sur', $dec26->area);
        $this->assertSame($kuyaOrgo->id, $dec26->personnel_id);
        $this->assertEqualsWithDelta(1200.00, (float) $dec26->driver_fee, 0.01);
        $this->assertEqualsWithDelta(3863.00, (float) $dec26->other_expenses, 0.01);
        $this->assertSame(8, Expense::where('delivery_id', $dec26->id)->count());
        $this->assertEqualsWithDelta(3863.00, (float) Expense::where('delivery_id', $dec26->id)->sum('amount'), 0.01);

        $dec26Sourcing = DeliverySourcingItem::where('delivery_id', $dec26->id)->get();
        $this->assertCount(11, $dec26Sourcing);
        $this->assertEqualsWithDelta(5610.00, (float) $dec26Sourcing->sum('line_total'), 0.01);

        // Dec 26 order statuses & exact commissions
        $dekxOrder->refresh();
        $this->assertSame('delivered', $dekxOrder->status);
        $this->assertSame($dec26->id, $dekxOrder->delivery_id);
        $this->assertSame('2026-12-26', $dekxOrder->delivered_at);
        $this->assertEqualsWithDelta(75.00, (float) $dekxOrder->commission_amount, 0.01);

        $papachitOrder->refresh();
        $this->assertSame('delivered', $papachitOrder->status);
        $this->assertEqualsWithDelta(121.00, (float) $papachitOrder->commission_amount, 0.01);

        $magnoliaOrder->refresh();
        $this->assertSame('delivered', $magnoliaOrder->status);
        $this->assertEqualsWithDelta(198.20, (float) $magnoliaOrder->commission_amount, 0.01);

        $erksOrder->refresh();
        $this->assertSame('delivered', $erksOrder->status);
        $this->assertEqualsWithDelta(169.80, (float) $erksOrder->commission_amount, 0.01);

        // Gerry Abaluna partial delivery
        $gerryOrder->refresh();
        $this->assertSame('partially_delivered', $gerryOrder->status);
        $this->assertNull($gerryOrder->delivery_id);
        $this->assertNull($gerryOrder->delivered_at);
        $this->assertEqualsWithDelta(161.00, (float) $gerryOrder->commission_amount, 0.01);

        $gerryDeliveredByName = $gerryOrder->items()->with('plant')->get()
            ->mapWithKeys(fn (OrderItem $oi) => [$oi->plant->name => (int) $oi->delivered_quantity])
            ->all();
        $this->assertSame([
            'Avocado Cardinal' => 2,
            'Apple Mango' => 6,
            'Eviarc Langka' => 2,
            'Avocado Seedless XL' => 0,
            'King Mango' => 1,
        ], $gerryDeliveredByName);
        $this->assertEqualsWithDelta(14440.00, (float) DeliveryOrderItem::where('delivery_id', $dec26->id)->get()->sum(fn ($di) => (float) $di->unit_price * (int) $di->quantity), 0.01);

        // Maureen Delustre Dec 27 pick-up
        $maureenOrder->refresh();
        $this->assertSame('delivered', $maureenOrder->status);
        $this->assertSame('2026-12-27', $maureenOrder->delivered_at);
        $this->assertEqualsWithDelta(30.00, (float) $maureenOrder->commission_amount, 0.01);
        $this->assertEqualsWithDelta(30.00, (float) $maureenOrder->secondary_commission_amount, 0.01);

        // Unnamed Person 1 Dec 27 pick-up
        $unnamed = Customer::where('first_name', 'Unnamed Person 1')->firstOrFail();
        $unnamedOrders = Order::where('customer_id', $unnamed->id)->get();
        $this->assertCount(1, $unnamedOrders);
        $unnamedOrder = $unnamedOrders->first();
        $this->assertSame('delivered', $unnamedOrder->status);
        $this->assertSame('2026-12-27', $unnamedOrder->ordered_at);
        $this->assertSame('2026-12-27', $unnamedOrder->delivered_at);
        $this->assertSame($cj->id, $unnamedOrder->personnel_id);
        $this->assertEqualsWithDelta(93.00, (float) $unnamedOrder->commission_amount, 0.01);
        $unnamedItems = $unnamedOrder->items()->with('plant')->get()
            ->mapWithKeys(fn (OrderItem $oi) => [$oi->plant->name => (int) $oi->quantity])
            ->all();
        $this->assertSame([
            'Pomegranate' => 3,
            'Giant Duhat' => 2,
            'Chico XL' => 2,
        ], $unnamedItems);

        // Jason Oraa Dec 27 delivery (legacy order untouched)
        $this->assertSame('will_pickup', $jasonLegacyOrder->fresh()->status);
        $dec27 = Delivery::where('delivery_date', '2026-12-27')->firstOrFail();
        $this->assertSame('Albay', $dec27->area);
        $this->assertSame(1, DeliverySourcingItem::where('delivery_id', $dec27->id)->count());
        $this->assertEqualsWithDelta(2070.00, (float) DeliverySourcingItem::where('delivery_id', $dec27->id)->sum('line_total'), 0.01);

        $jasonOrder = Order::where('delivery_id', $dec27->id)->firstOrFail();
        $this->assertSame('delivered', $jasonOrder->status);
        $this->assertSame('2026-12-27', $jasonOrder->delivered_at);
        $this->assertSame($cj->id, $jasonOrder->personnel_id);
        $this->assertEqualsWithDelta(620.50, (float) $jasonOrder->commission_amount, 0.01);
        $this->assertSame(1, $jasonOrder->items()->where('is_freebie', true)->where('unit_price', 0)->count());
        $this->assertSame(31, (int) $jasonOrder->items()->where('plant_id', $plants['Calamansi XL Fruiting']->id)->sum('quantity'));
        $this->assertSame(23, (int) $jasonOrder->items()->where('plant_id', $plants['Rambutan']->id)->sum('quantity'));

        // Physical stock reset assertions (25 plants, 268 total units)
        $expectedStocks = [
            'Calamansi XL Fruiting' => 61,
            'Grafted Pili XL' => 16,
            'Grafted Pili' => 49,
            'Chico XL' => 16,
            'Kasoy XL' => 10,
            'Macopa XL' => 5,
            'Pomegranate' => 3,
            'Ponkan' => 5,
            'Kiat-kiat XL' => 3,
            'Red Guava' => 17,
            'Giant Duhat' => 5,
            'Atis' => 1,
            'Sampalok' => 7,
            'Dalandan' => 6,
            'Pomelo Davao' => 2,
            'Guapple' => 4,
            'Guimaras Mango XL' => 4,
            'Guimaras Mango' => 2,
            'Lanzones' => 18,
            'Kamias' => 4,
            'Madre de Agua Rooted' => 9,
            'Durian' => 9,
            'Latexless Langka' => 1,
            'Paminta' => 8,
            'Bangkok Santol XL' => 3,
        ];

        $this->assertSame(268, (int) Plant::sum('stock_quantity'));
        $this->assertSame(25, Plant::where('stock_quantity', '>', 0)->count());
        $this->assertSame(25, InventoryStockLot::where('source_label', 'Physical Count (Dec 27)')->count());
        $this->assertSame(268, (int) InventoryStockLot::where('remaining_qty', '>', 0)->sum('remaining_qty'));

        foreach (Plant::all() as $plant) {
            $expected = $expectedStocks[$plant->name] ?? 0;
            $this->assertSame($expected, (int) $plant->stock_quantity, "Mismatch for {$plant->name}");
            $lotSum = (int) InventoryStockLot::where('plant_id', $plant->id)->where('remaining_qty', '>', 0)->sum('remaining_qty');
            $this->assertSame($expected, $lotSum, "Lot sum mismatch for {$plant->name}");
        }

        // Verify reporting/dashboard/delivery services operate cleanly
        $trips = app(DeliveryService::class)->listDeliveries();
        $this->assertCount(2, $trips);
        $dec26Trip = collect($trips)->firstWhere('delivery_date', '2026-12-26');
        $this->assertEqualsWithDelta(14440.00, (float) $dec26Trip['total_revenue'], 0.01);
        $this->assertCount(5, $dec26Trip['orders']);

        $dec27Trip = collect($trips)->firstWhere('delivery_date', '2026-12-27');
        $this->assertEqualsWithDelta(10600.00, (float) $dec27Trip['total_revenue'], 0.01);

        $report = app(ReportService::class)->getReportData('2026-12-01', '2026-12-31', 'delivered');
        // Papachit's order is dated 2026-10-21 (₱1,700), so December ordered_at net revenue is ₱27,070 - ₱1,700 = ₱25,370.
        $this->assertEqualsWithDelta(25370.00, (float) $report['summary']['net_revenue'], 0.01);

        $dashboard = app(DashboardService::class)->getAnalytics('delivered');
        $this->assertEqualsWithDelta(27070.00, (float) $dashboard['kpis']['net_revenue'], 0.01);

        // Run 000006 (add 5 x Paminta @ 100 to Jason Oraa Dec 27 delivery) TWICE to verify idempotency
        $pamintaMigration = require database_path('migrations/2026_12_27_000006_add_paminta_to_jason_oraa_dec27_delivery.php');
        $pamintaMigration->up();
        $pamintaMigration->up();

        $jasonOrder->refresh();
        $this->assertCount(4, $jasonOrder->items);
        $pamintaItem = $jasonOrder->items()->where('plant_id', $plants['Paminta']->id)->firstOrFail();
        $this->assertSame(5, (int) $pamintaItem->quantity);
        $this->assertSame(5, (int) $pamintaItem->delivered_quantity);
        $this->assertEqualsWithDelta(100.00, (float) $pamintaItem->unit_price, 0.01);
        $this->assertEqualsWithDelta(60.00, (float) $pamintaItem->cost_price, 0.01);
        $this->assertFalse((bool) $pamintaItem->is_freebie);
        $this->assertEqualsWithDelta(640.50, (float) $jasonOrder->commission_amount, 0.01);

        $dec27Items = DeliveryOrderItem::where('delivery_id', $dec27->id)->get();
        $this->assertSame(59, (int) $dec27Items->sum('quantity'));
        $this->assertEqualsWithDelta(11100.00, (float) $dec27Items->sum(fn ($di) => (float) $di->unit_price * (int) $di->quantity), 0.01);

        $updatedTrips = app(DeliveryService::class)->listDeliveries();
        $updatedDec27Trip = collect($updatedTrips)->firstWhere('delivery_date', '2026-12-27');
        $this->assertEqualsWithDelta(11100.00, (float) $updatedDec27Trip['total_revenue'], 0.01);
        $this->assertSame(59, (int) $updatedDec27Trip['total_plants']);

        // Stock counts stay at Dec 27 physical count (Paminta remains 8, total 268)
        $this->assertSame(8, (int) $plants['Paminta']->fresh()->stock_quantity);
        $this->assertSame(268, (int) Plant::sum('stock_quantity'));

        // Run 000007 (Dec 26 selling price updates + Rambutan sourcing Mama -> Ate BB) TWICE
        $dec26Reconcile = require database_path('migrations/2026_12_27_000007_reconcile_dec26_trip_prices_and_rambutan_source.php');
        $dec26Reconcile->up();
        $dec26Reconcile->up();

        $reconciledTrips = app(DeliveryService::class)->listDeliveries();
        $reconciledDec26 = collect($reconciledTrips)->firstWhere('delivery_date', '2026-12-26');
        $this->assertEqualsWithDelta(14800.00, (float) $reconciledDec26['total_revenue'], 0.01);
        $this->assertEqualsWithDelta(14800.00, (float) $reconciledDec26['revenue_sheet_totals']['total_sales'], 0.01);
        $this->assertEqualsWithDelta(7190.00, (float) $reconciledDec26['revenue_sheet_totals']['total_capital'], 0.01);
        $this->assertEqualsWithDelta(7610.00, (float) $reconciledDec26['revenue_sheet_totals']['total_subprofit'], 0.01);
        $this->assertEqualsWithDelta(2547.00, (float) $reconciledDec26['total_profit'], 0.01);

        $sheetRows = collect($reconciledDec26['revenue_sheet']);
        $findRow = fn (string $plantName, string $sourceName) => $sheetRows
            ->first(fn (array $r) => $r['plant_name'] === $plantName && $r['source_name'] === $sourceName);

        $avocadoRow = $findRow('Avocado Cardinal', 'Ate BB');
        $this->assertEqualsWithDelta(300.00, (float) $avocadoRow['avg_unit_price'], 0.01);
        $this->assertEqualsWithDelta(1500.00, (float) $avocadoRow['revenue'], 0.01);
        $this->assertEqualsWithDelta(700.00, (float) $avocadoRow['sub_profit'], 0.01);

        $chicoRow = $findRow('Chico', 'Ate BB');
        $this->assertEqualsWithDelta(200.00, (float) $chicoRow['avg_unit_price'], 0.01);
        $this->assertEqualsWithDelta(400.00, (float) $chicoRow['revenue'], 0.01);
        $this->assertEqualsWithDelta(160.00, (float) $chicoRow['sub_profit'], 0.01);

        $chicoXlRow = $findRow('Chico XL', 'Own Nursery');
        $this->assertEqualsWithDelta(350.00, (float) $chicoXlRow['avg_unit_price'], 0.01);
        $this->assertEqualsWithDelta(700.00, (float) $chicoXlRow['revenue'], 0.01);
        $this->assertEqualsWithDelta(510.00, (float) $chicoXlRow['sub_profit'], 0.01);

        $eviarcRow = $findRow('Eviarc Langka', 'Ate BB');
        $this->assertEqualsWithDelta(350.00, (float) $eviarcRow['avg_unit_price'], 0.01);
        $this->assertEqualsWithDelta(700.00, (float) $eviarcRow['revenue'], 0.01);
        $this->assertEqualsWithDelta(200.00, (float) $eviarcRow['sub_profit'], 0.01);

        $kingMangoRow = $findRow('King Mango', 'Ate BB');
        $this->assertEqualsWithDelta(350.00, (float) $kingMangoRow['avg_unit_price'], 0.01);
        $this->assertEqualsWithDelta(1400.00, (float) $kingMangoRow['revenue'], 0.01);
        $this->assertEqualsWithDelta(680.00, (float) $kingMangoRow['sub_profit'], 0.01);

        $rambutanOwnRow = $findRow('Rambutan', 'Own Nursery');
        $this->assertSame(2, (int) $rambutanOwnRow['qty']);
        $this->assertEqualsWithDelta(170.00, (float) $rambutanOwnRow['avg_unit_price'], 0.01);
        $this->assertEqualsWithDelta(340.00, (float) $rambutanOwnRow['revenue'], 0.01);
        $this->assertEqualsWithDelta(220.00, (float) $rambutanOwnRow['sub_profit'], 0.01);

        $rambutanAteBbRow = $findRow('Rambutan', 'Ate BB');
        $this->assertSame(3, (int) $rambutanAteBbRow['qty']);
        $this->assertEqualsWithDelta(200.00, (float) $rambutanAteBbRow['avg_unit_price'], 0.01);
        $this->assertEqualsWithDelta(600.00, (float) $rambutanAteBbRow['revenue'], 0.01);
        $this->assertEqualsWithDelta(300.00, (float) $rambutanAteBbRow['sub_profit'], 0.01);
        $this->assertNull($findRow('Rambutan', 'Mama'));

        $subtotals = collect($reconciledDec26['source_subtotals'])->keyBy('source_name');
        $this->assertSame(23, (int) $subtotals['Own Nursery']['qty']);
        $this->assertEqualsWithDelta(1580.00, (float) $subtotals['Own Nursery']['cost'], 0.01);
        $this->assertEqualsWithDelta(4840.00, (float) $subtotals['Own Nursery']['revenue'], 0.01);
        $this->assertEqualsWithDelta(3260.00, (float) $subtotals['Own Nursery']['sub_profit'], 0.01);

        $this->assertSame(40, (int) $subtotals['Ate BB']['qty']);
        $this->assertEqualsWithDelta(4750.00, (float) $subtotals['Ate BB']['cost'], 0.01);
        $this->assertEqualsWithDelta(8350.00, (float) $subtotals['Ate BB']['revenue'], 0.01);
        $this->assertEqualsWithDelta(3600.00, (float) $subtotals['Ate BB']['sub_profit'], 0.01);

        $this->assertSame(19, (int) $subtotals['Mama']['qty']);
        $this->assertEqualsWithDelta(860.00, (float) $subtotals['Mama']['cost'], 0.01);
        $this->assertEqualsWithDelta(1610.00, (float) $subtotals['Mama']['revenue'], 0.01);
        $this->assertEqualsWithDelta(750.00, (float) $subtotals['Mama']['sub_profit'], 0.01);

        // Updated commissions on Dec 26 orders
        $this->assertEqualsWithDelta(85.00, (float) $dekxOrder->fresh()->commission_amount, 0.01);
        $this->assertEqualsWithDelta(218.20, (float) $magnoliaOrder->fresh()->commission_amount, 0.01);
        $this->assertEqualsWithDelta(167.00, (float) $gerryOrder->fresh()->commission_amount, 0.01);
        $this->assertEqualsWithDelta(121.00, (float) $papachitOrder->fresh()->commission_amount, 0.01);
        $this->assertEqualsWithDelta(169.80, (float) $erksOrder->fresh()->commission_amount, 0.01);

        // Stocks still untouched
        $this->assertSame(268, (int) Plant::sum('stock_quantity'));
    }

    public function test_repair_migration_restores_jason_oraa_trip_sourcing_status_and_stocks_idempotently(): void
    {
        User::factory()->create(['username' => 'admin']);

        $grafted = Classification::firstOrCreate(['name' => 'Grafted']);
        $seedlings = Classification::firstOrCreate(['name' => 'Seedlings']);
        $budded = Classification::firstOrCreate(['name' => 'Budded']);
        $rooted = Classification::firstOrCreate(['name' => 'Rooted']);
        $coconut = Classification::firstOrCreate(['name' => 'Dwarf Coconut']);

        $plantsData = [
            ['Calamansi XL Fruiting', 'XL', 200, 75, 92, $budded],
            ['Grafted Pili XL', 'XL', 300, 150, 16, $grafted],
            ['Grafted Pili', 'Medium', 200, 80, 49, $grafted],
            ['Chico XL', 'XL', 300, 95, 16, $grafted],
            ['Kasoy XL', 'XL', 250, 90, 10, $seedlings],
            ['Macopa XL', 'XL', 250, 80, 5, $grafted],
            ['Pomegranate', 'Medium', 250, 60, 3, $seedlings],
            ['Ponkan', 'Medium', 300, 70, 5, $grafted],
            ['Kiat-kiat XL', 'XL', 250, 80, 3, $budded],
            ['Red Guava', 'Medium', 180, 50, 17, $seedlings],
            ['Giant Duhat', 'Medium', 200, 50, 5, $grafted],
            ['Atis', 'Medium', 200, 45, 1, $seedlings],
            ['Sampalok', 'Medium', 200, 45, 7, $seedlings],
            ['Dalandan', 'Medium', 180, 50, 6, $grafted],
            ['Pomelo Davao', 'Medium', 200, 45, 2, $grafted],
            ['Guapple', 'Medium', 180, 45, 4, $seedlings],
            ['Guimaras Mango XL', 'XL', 300, 120, 4, $grafted],
            ['Guimaras Mango', 'Medium', 200, 75, 2, $grafted],
            ['Lanzones', 'Medium', 200, 90, 18, $grafted],
            ['Kamias', 'Medium', 180, 45, 4, $grafted],
            ['Madre de Agua Rooted', 'Medium', 100, 50, 9, $rooted],
            ['Durian', 'Medium', 250, 95, 9, $grafted],
            ['Latexless Langka', 'Medium', 200, 60, 1, $grafted],
            ['Paminta', 'Medium', 150, 60, 13, $rooted],
            ['Bangkok Santol XL', 'XL', 250, 105, 3, $grafted],
            ['Rambutan', 'Medium', 200, 60, 23, $grafted],
            ['Tacunan', 'Medium', 200, 120, 5, $coconut],
        ];

        $plants = [];
        foreach ($plantsData as [$name, $size, $price, $cost, $stock, $classification]) {
            $p = Plant::create([
                'classification_id' => $classification->id,
                'name' => $name,
                'size' => $size,
                'price' => $price,
                'cost_price' => $cost,
                'stock_quantity' => $stock,
            ]);
            $plants[$name] = $p;
            InventoryStockLot::create([
                'plant_id' => $p->id,
                'source_label' => 'Drifted Lot',
                'received_at' => '2026-12-27',
                'initial_qty' => $stock,
                'remaining_qty' => $stock,
                'unit_cost' => $cost,
            ]);
        }

        $cj = Personnel::create([
            'first_name' => 'CJ',
            'last_name' => 'Tuazon',
            'role' => 'family_helper',
            'status' => 'active',
            'default_commission_rate' => 0.00,
            'default_trip_fee' => 0,
        ]);
        $jason = Customer::create(['first_name' => 'Jason', 'last_name' => 'Oraa', 'address' => 'Albay, Jovellar']);

        // Legacy empty order (must remain untouched)
        $legacyOrder = Order::create([
            'customer_id' => $jason->id,
            'ordered_at' => '2026-09-24',
            'status' => 'will_pickup',
            'price_type' => 'retail',
        ]);

        // Simulate broken live state: cancelled delivery without sourcing + reverted order with wrong items
        $brokenDelivery = Delivery::create([
            'delivery_date' => '2026-12-27',
            'area' => 'Albay',
            'status' => 'cancelled',
            'notes' => 'Dec 27 Albay delivery (Jason Oraa)',
            'driver_fee' => 0,
            'other_expenses' => 0,
        ]);

        $brokenOrder = Order::create([
            'customer_id' => $jason->id,
            'delivery_id' => null,
            'personnel_id' => $cj->id,
            'ordered_at' => '2026-12-27',
            'delivered_at' => null,
            'status' => 'waiting_delivery',
            'stock_deducted' => false,
            'price_type' => 'retail',
            'commission_rate' => 0.10,
            'commission_amount' => 0,
        ]);
        OrderItem::create([
            'order_id' => $brokenOrder->id,
            'plant_id' => $plants['Calamansi XL Fruiting']->id,
            'quantity' => 10,
            'delivered_quantity' => 0,
            'unit_price' => 150,
            'cost_price' => 75,
        ]);

        // Run repair migration TWICE to verify full idempotency
        $repair = require database_path('migrations/2026_12_27_000008_repair_jason_oraa_dec27_delivery_and_reset_stocks.php');
        $repair->up();
        $repair->up();

        // Exactly 1 completed Dec 27 Albay delivery
        $dec27Deliveries = Delivery::where('delivery_date', '2026-12-27')->get();
        $this->assertCount(1, $dec27Deliveries);
        $dec27 = $dec27Deliveries->first();
        $this->assertSame($brokenDelivery->id, $dec27->id);
        $this->assertSame('completed', $dec27->status);
        $this->assertSame('Albay', $dec27->area);

        // Sourcing restored: 23 x Rambutan from Alexi's Plant Nursery @ 90
        $sourcing = DeliverySourcingItem::where('delivery_id', $dec27->id)->with('supplier')->get();
        $this->assertCount(1, $sourcing);
        $this->assertSame("Alexi's Plant Nursery", $sourcing[0]->supplier->name);
        $this->assertSame($plants['Rambutan']->id, $sourcing[0]->plant_id);
        $this->assertSame(23, (int) $sourcing[0]->quantity);
        $this->assertEqualsWithDelta(90.00, (float) $sourcing[0]->unit_cost, 0.01);
        $this->assertEqualsWithDelta(2070.00, (float) $sourcing[0]->line_total, 0.01);

        // Jason Oraa Dec 27 order repaired (legacy order untouched)
        $this->assertSame('will_pickup', $legacyOrder->fresh()->status);
        $jasonOrder = $brokenOrder->fresh();
        $this->assertSame('delivered', $jasonOrder->status);
        $this->assertSame($dec27->id, $jasonOrder->delivery_id);
        $this->assertSame('2026-12-27', $jasonOrder->delivered_at);
        $this->assertTrue((bool) $jasonOrder->stock_deducted);
        $this->assertEqualsWithDelta(640.50, (float) $jasonOrder->commission_amount, 0.01);
        $this->assertCount(4, $jasonOrder->items);
        $this->assertSame(1, $jasonOrder->items()->where('is_freebie', true)->where('unit_price', 0)->count());

        $trips = app(DeliveryService::class)->listDeliveries();
        $this->assertCount(1, $trips);
        $this->assertEqualsWithDelta(11100.00, (float) $trips[0]['total_revenue'], 0.01);
        $this->assertSame(59, (int) $trips[0]['total_plants']);

        // Stocks reset to exact Dec 27 physical count (25 plants, 268 units)
        $this->assertSame(268, (int) Plant::sum('stock_quantity'));
        $this->assertSame(25, Plant::where('stock_quantity', '>', 0)->count());
        $this->assertSame(61, (int) $plants['Calamansi XL Fruiting']->fresh()->stock_quantity);
        $this->assertSame(8, (int) $plants['Paminta']->fresh()->stock_quantity);
        $this->assertSame(0, (int) $plants['Rambutan']->fresh()->stock_quantity);
        $this->assertSame(0, (int) $plants['Tacunan']->fresh()->stock_quantity);
        $this->assertSame(268, (int) InventoryStockLot::where('remaining_qty', '>', 0)->sum('remaining_qty'));
        $this->assertSame(25, InventoryStockLot::where('remaining_qty', '>', 0)->count());
        foreach (Plant::all() as $plant) {
            $lotSum = (int) InventoryStockLot::where('plant_id', $plant->id)->where('remaining_qty', '>', 0)->sum('remaining_qty');
            $this->assertSame((int) $plant->stock_quantity, $lotSum, "Lot sum mismatch for {$plant->name}");
        }
    }
}

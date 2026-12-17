<?php

namespace Tests\Feature;

use App\Models\Classification;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Personnel;
use App\Models\Plant;
use App\Models\TelegramLog;
use App\Models\TelegramRoute;
use App\Models\TelegramSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TelegramNotificationTest extends TestCase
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

    public function test_can_save_bot_settings_detect_and_auto_map_groups_and_send_test_message(): void
    {
        $user = $this->createUser();

        Http::fake([
            'https://api.telegram.org/bot*/getMe' => Http::response([
                'ok' => true,
                'result' => [
                    'id' => 999999,
                    'is_bot' => true,
                    'first_name' => "Leni's Nursery Orders",
                    'username' => 'lenis_nursery_test_bot',
                ],
            ], 200),
            'https://api.telegram.org/bot*/getUpdates*' => Http::response([
                'ok' => true,
                'result' => [
                    [
                        'update_id' => 101,
                        'message' => [
                            'message_id' => 1,
                            'chat' => ['id' => -100111, 'title' => 'Albay Orders', 'type' => 'supergroup'],
                            'text' => '/start',
                        ],
                    ],
                    [
                        'update_id' => 102,
                        'my_chat_member' => [
                            'chat' => ['id' => -100222, 'title' => 'Sorsogon Team', 'type' => 'group'],
                        ],
                    ],
                    [
                        'update_id' => 103,
                        'message' => [
                            'message_id' => 2,
                            'chat' => ['id' => -100333, 'title' => 'Pick-up', 'type' => 'group'],
                            'text' => 'hello',
                        ],
                    ],
                    [
                        'update_id' => 104,
                        'message' => [
                            'message_id' => 3,
                            'chat' => ['id' => -100444, 'title' => 'No address but will order', 'type' => 'group'],
                            'text' => 'test',
                        ],
                    ],
                ],
            ], 200),
            'https://api.telegram.org/bot*/sendMessage' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 77],
            ], 200),
        ]);

        // Visit /telegram settings page -> never leaks raw token
        $this->actingAs($user)
            ->put('/telegram/settings', [
                'enabled' => true,
                'bot_token' => '123456:ABC-TEST-TOKEN-9999',
            ])
            ->assertSessionHas('success');

        $this->actingAs($user)
            ->get('/telegram')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Telegram/Index')
                ->where('setting.enabled', true)
                ->where('setting.has_token', true)
                ->where('setting.masked_token', '123456••••••9999')
                ->has('routes', count(TelegramRoute::DEFAULT_ROUTES))
            );

        // Auto-detect groups and auto-match matching route names
        $this->actingAs($user)
            ->post('/telegram/detect-groups')
            ->assertSessionHas('success');

        $setting = TelegramSetting::current()->fresh();
        $this->assertSame('lenis_nursery_test_bot', $setting->bot_username);
        $this->assertCount(4, $setting->last_detected_chats);

        $this->assertSame('-100111', TelegramRoute::where('route_key', 'area:Albay')->first()->chat_id);
        $this->assertSame('-100222', TelegramRoute::where('route_key', 'area:Sorsogon')->first()->chat_id);
        $this->assertSame('-100333', TelegramRoute::where('route_key', 'pickup')->first()->chat_id);
        $this->assertSame('-100444', TelegramRoute::where('route_key', 'no_address')->first()->chat_id);

        // Send test message on Pick-up group
        $this->actingAs($user)
            ->post('/telegram/routes/pickup/test')
            ->assertSessionHas('success');

        Http::assertSent(function (HttpClientRequest $req): bool {
            return str_contains($req->url(), '/sendMessage')
                && (string) $req['chat_id'] === '-100333'
                && str_contains((string) $req['text'], 'Pick-up');
        });

        $this->assertDatabaseHas('telegram_logs', [
            'route_key' => 'pickup',
            'chat_id' => '-100333',
            'status' => 'sent',
        ]);
    }

    public function test_new_orders_route_to_pickup_no_address_and_area_groups_from_pos_and_quick_entry(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Grafted']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Calamansi',
            'price' => 200,
            'cost_price' => 80,
            'stock_quantity' => 50,
        ]);

        TelegramSetting::current()->update([
            'enabled' => true,
            'bot_token' => '123456:ABC-TEST-TOKEN-9999',
        ]);

        TelegramRoute::where('route_key', 'pickup')->update(['chat_id' => '-100333', 'chat_title' => 'Pick-up', 'enabled' => true]);
        TelegramRoute::where('route_key', 'no_address')->update(['chat_id' => '-100444', 'chat_title' => 'No Address', 'enabled' => true]);
        TelegramRoute::where('route_key', 'area:Albay')->update(['chat_id' => '-100111', 'chat_title' => 'Albay Orders', 'enabled' => true]);
        TelegramRoute::where('route_key', 'area:Sorsogon')->update(['chat_id' => '-100222', 'chat_title' => 'Sorsogon Orders', 'enabled' => true]);

        Http::fake([
            'https://api.telegram.org/bot*/sendMessage' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 88],
            ], 200),
        ]);

        $albayCust = Customer::create([
            'first_name' => 'Ana',
            'last_name' => 'Cruz',
            'fb_name' => 'Ana Cruz FB',
            'contact_no' => '09171234567',
            'address' => 'Albay, Legazpi',
            'landmark' => 'Near Cathedral',
            'lead_status' => 'converted',
        ]);

        $noAddrCust = Customer::create([
            'first_name' => 'Ben',
            'last_name' => 'Lim',
            'address' => 'N/A',
            'lead_status' => 'new',
        ]);
        $handler = Personnel::create([
            'first_name' => 'Blanidel',
            'last_name' => 'Tuazon',
            'role' => 'sales_handler',
            'default_commission_rate' => 0.10,
            'status' => 'active',
        ]);

        // 1. Will Pickup order with Albay address -> routes strictly to Pick-up (-100333)
        $this->actingAs($user)->post('/orders', [
            'customer_id' => $albayCust->id,
            'personnel_id' => $handler->id,
            'ordered_at' => '2026-12-11',
            'status' => 'will_pickup',
            'price_type' => 'pickup',
            'items' => [['plant_id' => $plant->id, 'quantity' => 2]],
        ]);

        // 2. N/A address will_order -> routes strictly to No Address (-100444)
        $this->actingAs($user)->post('/orders', [
            'customer_id' => $noAddrCust->id,
            'personnel_id' => $handler->id,
            'ordered_at' => '2026-12-11',
            'status' => 'will_order',
            'price_type' => 'retail',
            'items' => [['plant_id' => $plant->id, 'quantity' => 1]],
        ]);

        // 3. Albay waiting_delivery -> routes to Albay (-100111)
        $this->actingAs($user)->post('/orders', [
            'customer_id' => $albayCust->id,
            'personnel_id' => $handler->id,
            'ordered_at' => '2026-12-11',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
            'items' => [['plant_id' => $plant->id, 'quantity' => 3]],
        ]);

        // 4. Quick Entry Sorsogon order -> routes to Sorsogon (-100222)
        $this->actingAs($user)->postJson('/orders/quick-entry', [
            'full_name' => 'Cara Diaz',
            'address' => 'Sorsogon, Bulan',
            'contact_no' => '09180001111',
            'personnel_id' => $handler->id,
            'ordered_at' => '2026-12-11',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
            'items' => [['plant_id' => $plant->id, 'quantity' => 2]],
        ])->assertStatus(201);

        $sentRequests = Http::recorded()->map(fn ($pair) => $pair[0]);
        $this->assertCount(4, $sentRequests);

        $pickupReq = $sentRequests->first(fn (HttpClientRequest $r) => (string) $r['chat_id'] === '-100333');
        $this->assertNotNull($pickupReq);
        $this->assertStringContainsString('Ana Cruz', (string) $pickupReq['text']);
        $this->assertStringContainsString('Pick-up', (string) $pickupReq['text']);

        $noAddrReq = $sentRequests->first(fn (HttpClientRequest $r) => (string) $r['chat_id'] === '-100444');
        $this->assertNotNull($noAddrReq);
        $this->assertStringContainsString('Ben Lim', (string) $noAddrReq['text']);
        $this->assertStringContainsString('No address yet', (string) $noAddrReq['text']);

        $albayReq = $sentRequests->first(fn (HttpClientRequest $r) => (string) $r['chat_id'] === '-100111');
        $this->assertNotNull($albayReq);
        $this->assertStringContainsString('Albay, Legazpi', (string) $albayReq['text']);
        $this->assertStringContainsString('Near Cathedral', (string) $albayReq['text']);
        $this->assertStringContainsString('Calamansi', (string) $albayReq['text']);

        $sorsogonReq = $sentRequests->first(fn (HttpClientRequest $r) => (string) $r['chat_id'] === '-100222');
        $this->assertNotNull($sorsogonReq);
        $this->assertStringContainsString('Cara Diaz', (string) $sorsogonReq['text']);
        $this->assertStringContainsString('Sorsogon, Bulan', (string) $sorsogonReq['text']);
    }

    public function test_telegram_api_failure_does_not_block_order_creation_and_logs_error(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Grafted']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Mango',
            'price' => 250,
            'cost_price' => 100,
            'stock_quantity' => 20,
        ]);
        $customer = Customer::create([
            'first_name' => 'Dino',
            'last_name' => 'Perez',
            'address' => 'Albay, Daraga',
            'lead_status' => 'converted',
        ]);
        $handler = Personnel::create([
            'first_name' => 'Blanidel',
            'last_name' => 'Tuazon',
            'role' => 'sales_handler',
            'status' => 'active',
        ]);

        TelegramSetting::current()->update([
            'enabled' => true,
            'bot_token' => '123456:ABC-TEST-TOKEN-9999',
        ]);
        TelegramRoute::where('route_key', 'area:Albay')->update(['chat_id' => '-100111', 'chat_title' => 'Albay', 'enabled' => true]);

        Http::fake([
            'https://api.telegram.org/bot*/sendMessage' => Http::response([
                'ok' => false,
                'description' => 'Bad Request: chat not found',
            ], 400),
        ]);

        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $customer->id,
                'personnel_id' => $handler->id,
                'ordered_at' => '2026-12-11',
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'items' => [['plant_id' => $plant->id, 'quantity' => 1]],
            ])
            ->assertSessionHas('success');

        $this->assertSame(1, Order::count());
        $log = TelegramLog::firstOrFail();
        $this->assertSame('failed', $log->status);
        $this->assertStringContainsString('chat not found', (string) $log->error_message);
    }

    public function test_skipped_orders_are_logged_with_reason_when_alerts_paused_or_route_unlinked(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Grafted']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Santol',
            'price' => 200,
            'cost_price' => 80,
            'stock_quantity' => 20,
        ]);
        $albayCust = Customer::create([
            'first_name' => 'Eva',
            'last_name' => 'Cruz',
            'address' => 'Albay, Legazpi',
            'lead_status' => 'converted',
        ]);
        $masbateCust = Customer::create([
            'first_name' => 'Gil',
            'last_name' => 'Torres',
            'address' => 'Masbate, Cataingan',
            'lead_status' => 'converted',
        ]);
        $handler = Personnel::create([
            'first_name' => 'Blanidel',
            'last_name' => 'Tuazon',
            'role' => 'sales_handler',
            'status' => 'active',
        ]);

        Http::fake();

        TelegramSetting::current()->update([
            'enabled' => false,
            'bot_token' => '123456:ABC-TEST-TOKEN-9999',
        ]);
        TelegramRoute::where('route_key', 'area:Albay')->update(['chat_id' => '-100111', 'chat_title' => 'Albay', 'enabled' => true]);

        // Alerts paused -> logs skipped with clear reason
        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $albayCust->id,
                'personnel_id' => $handler->id,
                'ordered_at' => '2026-12-11',
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'items' => [['plant_id' => $plant->id, 'quantity' => 1]],
            ])
            ->assertSessionHas('success');

        Http::assertNothingSent();
        $pausedLog = TelegramLog::latest('id')->firstOrFail();
        $this->assertSame('skipped', $pausedLog->status);
        $this->assertStringContainsString('turned off', (string) $pausedLog->error_message);

        // Turn alerts on, create Masbate order where Masbate group is unlinked
        TelegramSetting::current()->update(['enabled' => true]);
        $this->actingAs($user)
            ->post('/orders', [
                'customer_id' => $masbateCust->id,
                'personnel_id' => $handler->id,
                'ordered_at' => '2026-12-11',
                'status' => 'waiting_delivery',
                'price_type' => 'retail',
                'items' => [['plant_id' => $plant->id, 'quantity' => 1]],
            ])
            ->assertSessionHas('success');

        Http::assertNothingSent();
        $unlinkedLog = TelegramLog::latest('id')->firstOrFail();
        $this->assertSame('skipped', $unlinkedLog->status);
        $this->assertSame('area:Masbate', $unlinkedLog->route_key);
        $this->assertStringContainsString('Masbate', (string) $unlinkedLog->error_message);
    }

    public function test_can_test_routing_with_latest_order_for_sorsogon_gubat_address(): void
    {
        $user = $this->createUser();
        $class = Classification::create(['name' => 'Grafted']);
        $plant = Plant::create([
            'classification_id' => $class->id,
            'name' => 'Rambutan',
            'price' => 180,
            'cost_price' => 80,
            'stock_quantity' => 15,
        ]);
        $customer = Customer::create([
            'first_name' => 'Lorna',
            'last_name' => 'Santos',
            'address' => 'Sorsogon, Gubat ,naagtan purok2',
            'lead_status' => 'converted',
        ]);
        $order = Order::create([
            'customer_id' => $customer->id,
            'ordered_at' => '2026-12-11',
            'status' => 'waiting_delivery',
            'price_type' => 'retail',
        ]);
        $order->items()->create([
            'plant_id' => $plant->id,
            'quantity' => 2,
            'unit_price' => 180,
            'cost_price' => 80,
        ]);

        TelegramSetting::current()->update([
            'enabled' => true,
            'bot_token' => '123456:ABC-TEST-TOKEN-9999',
        ]);
        TelegramRoute::where('route_key', 'area:Sorsogon')->update([
            'chat_id' => '-100222',
            'chat_title' => 'Sorsogon Group',
            'enabled' => true,
        ]);

        Http::fake([
            'https://api.telegram.org/bot*/sendMessage' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 99],
            ], 200),
        ]);

        $this->actingAs($user)
            ->post('/telegram/test-latest-order')
            ->assertSessionHas('success');

        Http::assertSent(function (HttpClientRequest $req): bool {
            return str_contains($req->url(), '/sendMessage')
                && (string) $req['chat_id'] === '-100222'
                && str_contains((string) $req['text'], 'Lorna Santos')
                && str_contains((string) $req['text'], 'Sorsogon, Gubat');
        });

        $this->assertDatabaseHas('telegram_logs', [
            'order_id' => $order->id,
            'route_key' => 'area:Sorsogon',
            'status' => 'sent',
        ]);
    }
}

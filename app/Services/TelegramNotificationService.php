<?php

namespace App\Services;

use App\Models\Order;
use App\Models\TelegramLog;
use App\Models\TelegramRoute;
use App\Models\TelegramSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramNotificationService
{
    private const STATUS_LABELS = [
        'delivered' => 'Delivered',
        'partially_delivered' => 'Partially Delivered',
        'waiting_delivery' => 'Waiting Delivery',
        'will_order' => 'Will Order',
        'will_pickup' => 'Will Pickup',
        'cancelled' => 'Cancelled',
    ];

    private const PRICE_TYPE_LABELS = [
        'retail' => 'Retail',
        'pickup' => 'Pickup / Reseller',
        'discounted' => 'Discounted',
    ];

    public function __construct(private readonly DeliveryService $deliveryService)
    {
    }

    public function ensureDefaultRoutes(): void
    {
        foreach (TelegramRoute::DEFAULT_ROUTES as $def) {
            TelegramRoute::firstOrCreate(
                ['route_key' => $def['route_key']],
                [
                    'label' => $def['label'],
                    'chat_id' => null,
                    'chat_title' => null,
                    'enabled' => true,
                ]
            );
        }
    }

    public function getSetting(): TelegramSetting
    {
        return TelegramSetting::current();
    }

    public function maskToken(?string $token): ?string
    {
        $raw = trim((string) $token);
        if ($raw === '') {
            return null;
        }
        $len = strlen($raw);
        if ($len <= 10) {
            return str_repeat('•', $len);
        }

        return substr($raw, 0, 6).'••••••'.substr($raw, -4);
    }

    /**
     * Determine which Telegram route applies to an order:
     * 1. Pick-up (`will_pickup`) -> 'pickup'
     * 2. No address / N/A -> 'no_address'
     * 3. Bicol delivery area from customer address -> 'area:<Area>'
     *
     * @return array{route_key: string, route_label: string}
     */
    public function resolveRouteForOrder(Order $order): array
    {
        $order->loadMissing('customer:id,first_name,last_name,fb_name,contact_no,address,landmark');

        if ($order->status === 'will_pickup') {
            return [
                'route_key' => 'pickup',
                'route_label' => 'Pick-up',
            ];
        }

        $location = $this->deliveryService->resolveLocation($order->customer?->address);
        if ($location['is_na']) {
            return [
                'route_key' => 'no_address',
                'route_label' => 'No Address',
            ];
        }

        return [
            'route_key' => 'area:'.$location['area'],
            'route_label' => $location['area'],
        ];
    }

    public function formatOrderMessage(Order $order, string $routeLabel): string
    {
        $order->loadMissing([
            'customer:id,first_name,last_name,fb_name,contact_no,address,landmark',
            'personnel:id,first_name,last_name',
            'secondaryPersonnel:id,first_name,last_name',
            'items.plant:id,name,price',
        ]);

        $customerName = $order->customer?->displayName() ?? 'Unknown Customer';
        $realName = $order->customer?->secondaryName();
        $contact = trim((string) ($order->customer?->contact_no ?? ''));
        $address = trim((string) ($order->customer?->address ?? ''));
        $landmark = trim((string) ($order->customer?->landmark ?? ''));
        $statusLabel = self::STATUS_LABELS[$order->status] ?? $order->status;
        $priceTypeLabel = self::PRICE_TYPE_LABELS[$order->price_type] ?? ($order->price_type ?: 'Retail');

        $lines = [];
        $lines[] = '🌿 <b>NEW ORDER #'.(int) $order->id.'</b> — <b>'.e($routeLabel).'</b>';
        $lines[] = '';
        $lines[] = '👤 <b>'.e($customerName).'</b>';

        if ($realName !== null) {
            $lines[] = '🪪 Name: '.e($realName);
        }
        if ($contact !== '' && strtoupper($contact) !== 'N/A') {
            $lines[] = '📞 '.e($contact);
        }

        $addressDisplay = ($address === '' || strtoupper($address) === 'N/A') ? 'No address yet' : $address;
        $lines[] = '📍 '.e($addressDisplay);

        if ($landmark !== '' && strtoupper($landmark) !== 'N/A') {
            $lines[] = '🏁 Landmark: '.e($landmark);
        }

        $lines[] = '';
        $lines[] = '📦 <b>Order Items</b> ('.e($statusLabel).' · '.e($priceTypeLabel).')';

        $gross = 0.0;
        $totalQty = 0;
        if ($order->items->isEmpty()) {
            $lines[] = $order->status === 'will_pickup'
                ? '• No plants selected yet (customer will pick on arrival)'
                : '• No plants selected yet (customer will confirm items later)';
        } else {
            foreach ($order->items as $item) {
                $qty = (int) $item->quantity;
                $unitPrice = (float) ($item->unit_price ?? $item->plant?->price ?? 0);
                $lineTotal = round($unitPrice * $qty, 2);
                $gross += $lineTotal;
                $totalQty += $qty;
                $plantName = $item->plant?->name ?? 'Plant #'.$item->plant_id;
                $lines[] = $item->is_freebie
                    ? '• '.$qty.'× '.e($plantName).' — 🎁 FREEBIE'
                    : '• '.$qty.'× '.e($plantName).' — ₱'.number_format($lineTotal, 2);
            }
        }

        $discount = round((float) ($order->order_discount ?? 0), 2);
        $shippingFee = round(max(0.0, (float) ($order->shipping_fee ?? 0)), 2);
        $netTotal = max(0.0, round($gross - $discount, 2)) + $shippingFee;

        $lines[] = '';
        if ($discount > 0) {
            $lines[] = '🏷️ Discount: -₱'.number_format($discount, 2);
        }
        if ($shippingFee > 0) {
            $lines[] = '🚚 Shipping Fee: +₱'.number_format($shippingFee, 2);
        }
        $lines[] = $order->items->isEmpty() && $shippingFee <= 0
            ? '💰 <b>Total: TBD</b> (0 plants)'
            : '💰 <b>Total: ₱'.number_format($netTotal, 2).'</b> ('.$totalQty.' plant'.($totalQty === 1 ? '' : 's').')';
        $lines[] = '📅 Date: '.e((string) ($order->ordered_at ?: 'N/A'));

        $staffNames = array_values(array_filter([
            $order->personnel ? trim($order->personnel->first_name.' '.$order->personnel->last_name) : '',
            $order->secondaryPersonnel ? trim($order->secondaryPersonnel->first_name.' '.$order->secondaryPersonnel->last_name) : '',
        ], fn (string $n) => $n !== ''));
        if ($staffNames !== []) {
            $lines[] = '🧑‍💼 Staff: '.e(implode(' & ', $staffNames));
        }

        return implode("\n", $lines);
    }

    /**
     * @return array{status: string, route_key: ?string, route_label: ?string, message: string}
     */
    public function notifyNewOrder(Order $order): array
    {
        $resolved = null;

        try {
            $setting = $this->getSetting();
            if (empty($setting->bot_token)) {
                return [
                    'status' => 'skipped',
                    'route_key' => null,
                    'route_label' => null,
                    'message' => 'No Telegram bot token saved yet.',
                ];
            }

            if ($order->status === 'cancelled') {
                $reason = 'Cancelled orders do not send Telegram alerts.';
                $this->recordLog(
                    $order->id,
                    'cancelled',
                    null,
                    'Cancelled',
                    'skipped',
                    $reason,
                );

                return [
                    'status' => 'skipped',
                    'route_key' => 'cancelled',
                    'route_label' => 'Cancelled',
                    'message' => $reason,
                ];
            }

            $this->ensureDefaultRoutes();
            $resolved = $this->resolveRouteForOrder($order);

            if (! $setting->enabled) {
                $reason = 'Automatic order alerts are turned off.';
                $this->recordLog(
                    $order->id,
                    $resolved['route_key'],
                    null,
                    $resolved['route_label'],
                    'skipped',
                    $reason,
                );

                return [
                    'status' => 'skipped',
                    'route_key' => $resolved['route_key'],
                    'route_label' => $resolved['route_label'],
                    'message' => $reason,
                ];
            }

            $route = TelegramRoute::query()
                ->where('route_key', $resolved['route_key'])
                ->first();

            if (! $route || trim((string) $route->chat_id) === '') {
                $reason = "No group chat linked for {$resolved['route_label']}.";
                $this->recordLog(
                    $order->id,
                    $resolved['route_key'],
                    null,
                    $resolved['route_label'],
                    'skipped',
                    $reason,
                );

                return [
                    'status' => 'skipped',
                    'route_key' => $resolved['route_key'],
                    'route_label' => $resolved['route_label'],
                    'message' => $reason,
                ];
            }

            if (! $route->enabled) {
                $reason = "Alerts for {$route->label} are switched off.";
                $this->recordLog(
                    $order->id,
                    $route->route_key,
                    $route->chat_id,
                    $route->chat_title ?: $resolved['route_label'],
                    'skipped',
                    $reason,
                );

                return [
                    'status' => 'skipped',
                    'route_key' => $route->route_key,
                    'route_label' => $resolved['route_label'],
                    'message' => $reason,
                ];
            }

            $message = $this->formatOrderMessage($order, $resolved['route_label']);
            $res = $this->sendHtmlMessage((string) $setting->bot_token, $route, $message, $order->id);

            return [
                'status' => $res['ok'] ? 'sent' : 'failed',
                'route_key' => $route->route_key,
                'route_label' => $resolved['route_label'],
                'message' => $res['ok']
                    ? "Sent Order #{$order->id} ({$resolved['route_label']}) to ".($route->chat_title ?: $route->chat_id).'.'
                    : "Failed sending Order #{$order->id} ({$resolved['route_label']}): ".($res['error'] ?? 'Unknown error.'),
            ];
        } catch (\Throwable $e) {
            Log::error('Telegram order notification failed', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            try {
                $this->recordLog(
                    $order->id,
                    $resolved['route_key'] ?? 'error',
                    null,
                    $resolved['route_label'] ?? 'Error',
                    'failed',
                    $e->getMessage(),
                );
            } catch (\Throwable) {
                // Keep order creation isolated even if log insert fails
            }

            return [
                'status' => 'failed',
                'route_key' => $resolved['route_key'] ?? 'error',
                'route_label' => $resolved['route_label'] ?? 'Error',
                'message' => 'Telegram error: '.$e->getMessage(),
            ];
        }
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function sendTestMessage(TelegramRoute $route): array
    {
        $setting = $this->getSetting();
        $token = trim((string) ($setting->bot_token ?? ''));
        if ($token === '') {
            return ['ok' => false, 'message' => 'Save your Telegram bot token first before testing.'];
        }
        if (trim((string) $route->chat_id) === '') {
            return ['ok' => false, 'message' => "No group chat linked for {$route->label} yet."];
        }

        $html = "✅ <b>Leni's Nursery Connected!</b>\n"
            ."This group is linked to: <b>".e($route->label)."</b>.\n"
            .'New orders matching this route will arrive here automatically.';

        $res = $this->sendHtmlMessage($token, $route, $html, null);

        if ($res['ok']) {
            return ['ok' => true, 'message' => "Test message sent to {$route->label} ({$route->chat_title})."];
        }

        return ['ok' => false, 'message' => 'Failed to send test message: '.($res['error'] ?? 'Unknown Telegram error.')];
    }

    /**
     * Verify bot token via getMe, scan recent updates via getUpdates, store detected groups,
     * and auto-map unlinked routes where group names clearly match.
     *
     * @return array{ok: bool, bot_username: ?string, bot_name: ?string, chats: array, auto_mapped: int, error: ?string}
     */
    public function detectGroups(): array
    {
        $setting = $this->getSetting();
        $token = trim((string) ($setting->bot_token ?? ''));

        if ($token === '') {
            return [
                'ok' => false,
                'bot_username' => $setting->bot_username,
                'bot_name' => $setting->bot_name,
                'chats' => $setting->last_detected_chats ?? [],
                'auto_mapped' => 0,
                'error' => 'Paste and save your Telegram bot token first.',
            ];
        }

        try {
            $meResp = Http::timeout(8)->get("https://api.telegram.org/bot{$token}/getMe");
            $meJson = $meResp->json() ?? [];
            if (! $meResp->successful() || empty($meJson['ok'])) {
                return [
                    'ok' => false,
                    'bot_username' => $setting->bot_username,
                    'bot_name' => $setting->bot_name,
                    'chats' => $setting->last_detected_chats ?? [],
                    'auto_mapped' => 0,
                    'error' => $meJson['description'] ?? 'Could not verify bot token with Telegram.',
                ];
            }

            $botUsername = $meJson['result']['username'] ?? null;
            $botName = $meJson['result']['first_name'] ?? null;

            $updResp = Http::timeout(8)->get("https://api.telegram.org/bot{$token}/getUpdates", [
                'limit' => 100,
                'allowed_updates' => json_encode(['message', 'edited_message', 'my_chat_member', 'channel_post']),
            ]);
            $updJson = $updResp->json() ?? [];

            if (! $updResp->successful() || empty($updJson['ok'])) {
                return [
                    'ok' => false,
                    'bot_username' => $botUsername,
                    'bot_name' => $botName,
                    'chats' => $setting->last_detected_chats ?? [],
                    'auto_mapped' => 0,
                    'error' => $updJson['description'] ?? 'Could not fetch recent Telegram group updates.',
                ];
            }

            $chatMap = [];
            foreach ($setting->last_detected_chats ?? [] as $existing) {
                if (! empty($existing['chat_id'])) {
                    $chatMap[(string) $existing['chat_id']] = $existing;
                }
            }

            foreach ($updJson['result'] ?? [] as $update) {
                $candidates = [
                    $update['message']['chat'] ?? null,
                    $update['edited_message']['chat'] ?? null,
                    $update['my_chat_member']['chat'] ?? null,
                    $update['channel_post']['chat'] ?? null,
                ];

                foreach ($candidates as $chat) {
                    if (! is_array($chat) || ! isset($chat['id'])) {
                        continue;
                    }
                    $type = (string) ($chat['type'] ?? '');
                    if (! in_array($type, ['group', 'supergroup', 'channel'], true)) {
                        continue;
                    }
                    $cid = (string) $chat['id'];
                    $title = trim((string) ($chat['title'] ?? 'Group '.$cid));
                    $chatMap[$cid] = [
                        'chat_id' => $cid,
                        'title' => $title,
                        'type' => $type,
                    ];
                }
            }

            $detectedChats = array_values($chatMap);
            usort($detectedChats, fn (array $a, array $b): int => strnatcasecmp($a['title'] ?? '', $b['title'] ?? ''));

            $setting->update([
                'bot_username' => $botUsername,
                'bot_name' => $botName,
                'last_detected_chats' => $detectedChats,
            ]);

            $this->ensureDefaultRoutes();
            $routesByKey = TelegramRoute::query()->get()->keyBy('route_key');
            $autoMapped = 0;

            foreach ($detectedChats as $chat) {
                $matchedKey = $this->matchRouteKeyForChatTitle((string) ($chat['title'] ?? ''));
                if ($matchedKey === null) {
                    continue;
                }
                /** @var TelegramRoute|null $route */
                $route = $routesByKey->get($matchedKey);
                if ($route && trim((string) $route->chat_id) === '') {
                    $route->update([
                        'chat_id' => $chat['chat_id'],
                        'chat_title' => $chat['title'],
                    ]);
                    $autoMapped++;
                }
            }

            return [
                'ok' => true,
                'bot_username' => $botUsername,
                'bot_name' => $botName,
                'chats' => $detectedChats,
                'auto_mapped' => $autoMapped,
                'error' => null,
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'bot_username' => $setting->bot_username,
                'bot_name' => $setting->bot_name,
                'chats' => $setting->last_detected_chats ?? [],
                'auto_mapped' => 0,
                'error' => $e->getMessage(),
            ];
        }
    }

    private function matchRouteKeyForChatTitle(string $title): ?string
    {
        $lower = mb_strtolower(trim($title));
        if ($lower === '') {
            return null;
        }

        if (str_contains($lower, 'pick-up') || str_contains($lower, 'pickup') || str_contains($lower, 'pick up')) {
            return 'pickup';
        }
        if (str_contains($lower, 'no address') || str_contains($lower, 'no-address')) {
            return 'no_address';
        }
        if (str_contains($lower, 'partido')) {
            return 'area:Camarines Sur (Partido)';
        }
        if (str_contains($lower, 'camarines norte') || str_contains($lower, 'cam norte') || str_contains($lower, 'cam. norte')) {
            return 'area:Camarines Norte';
        }
        if (str_contains($lower, 'camarines sur') || str_contains($lower, 'cam sur') || str_contains($lower, 'cam. sur')) {
            return 'area:Camarines Sur';
        }
        if (str_contains($lower, 'albay')) {
            return 'area:Albay';
        }
        if (str_contains($lower, 'sorsogon')) {
            return 'area:Sorsogon';
        }
        if (str_contains($lower, 'catanduanes')) {
            return 'area:Catanduanes';
        }
        if (str_contains($lower, 'masbate')) {
            return 'area:Masbate';
        }
        if (str_contains($lower, 'other')) {
            return 'area:Other';
        }

        return null;
    }

    /**
     * @return array{ok: bool, error: ?string}
     */
    private function sendHtmlMessage(string $token, TelegramRoute $route, string $html, ?int $orderId = null): array
    {
        $chatId = (string) $route->chat_id;

        try {
            $resp = Http::timeout(6)->post("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id' => $chatId,
                'text' => $html,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ]);
            $json = $resp->json() ?? [];

            // Automatically handle group -> supergroup migration ID changes
            if (! empty($json['parameters']['migrate_to_chat_id'])) {
                $newChatId = (string) $json['parameters']['migrate_to_chat_id'];
                $route->update(['chat_id' => $newChatId]);
                $chatId = $newChatId;

                $resp = Http::timeout(6)->post("https://api.telegram.org/bot{$token}/sendMessage", [
                    'chat_id' => $chatId,
                    'text' => $html,
                    'parse_mode' => 'HTML',
                    'disable_web_page_preview' => true,
                ]);
                $json = $resp->json() ?? [];
            }

            $ok = $resp->successful() && ! empty($json['ok']);
            $err = $ok ? null : (string) ($json['description'] ?? "HTTP {$resp->status()}");

            $this->recordLog($orderId, $route->route_key, $chatId, $route->chat_title, $ok ? 'sent' : 'failed', $err);

            return ['ok' => $ok, 'error' => $err];
        } catch (\Throwable $e) {
            $this->recordLog($orderId, $route->route_key, $chatId, $route->chat_title, 'failed', $e->getMessage());

            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private function recordLog(
        ?int $orderId,
        string $routeKey,
        ?string $chatId,
        ?string $chatTitle,
        string $status,
        ?string $errorMessage,
    ): void {
        TelegramLog::create([
            'order_id' => $orderId,
            'route_key' => $routeKey,
            'chat_id' => $chatId,
            'chat_title' => $chatTitle,
            'status' => $status,
            'error_message' => $errorMessage ? mb_substr($errorMessage, 0, 490) : null,
            'sent_at' => now(),
        ]);

        // Keep log table tidy (latest 100 entries)
        $cutoffId = TelegramLog::query()
            ->orderByDesc('id')
            ->skip(100)
            ->value('id');

        if ($cutoffId) {
            TelegramLog::query()->where('id', '<=', $cutoffId)->delete();
        }
    }
}

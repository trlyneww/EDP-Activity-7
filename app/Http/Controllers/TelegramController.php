<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\TelegramLog;
use App\Models\TelegramRoute;
use App\Services\TelegramNotificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TelegramController extends Controller
{
    public function index(TelegramNotificationService $service): Response
    {
        $service->ensureDefaultRoutes();
        $setting = $service->getSetting();

        $orderIndex = [];
        foreach (TelegramRoute::DEFAULT_ROUTES as $idx => $def) {
            $orderIndex[$def['route_key']] = $idx;
        }

        $routes = TelegramRoute::query()
            ->get()
            ->sortBy(fn (TelegramRoute $r) => $orderIndex[$r->route_key] ?? 999)
            ->map(fn (TelegramRoute $r) => [
                'id' => $r->id,
                'route_key' => $r->route_key,
                'label' => $r->label,
                'chat_id' => $r->chat_id ?? '',
                'chat_title' => $r->chat_title ?? '',
                'enabled' => (bool) $r->enabled,
            ])
            ->values()
            ->all();

        $logs = TelegramLog::query()
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(fn (TelegramLog $log) => [
                'id' => $log->id,
                'order_id' => $log->order_id,
                'route_key' => $log->route_key,
                'chat_title' => $log->chat_title ?: $log->chat_id,
                'status' => $log->status,
                'error_message' => $log->error_message,
                'sent_at' => $log->sent_at?->format('Y-m-d H:i') ?? (string) $log->getRawOriginal('sent_at'),
            ])
            ->values()
            ->all();

        return Inertia::render('Telegram/Index', [
            'setting' => [
                'enabled' => (bool) $setting->enabled,
                'has_token' => ! empty($setting->bot_token),
                'masked_token' => $service->maskToken($setting->bot_token),
                'bot_username' => $setting->bot_username,
                'bot_name' => $setting->bot_name,
                'detected_chats' => $setting->last_detected_chats ?? [],
            ],
            'routes' => $routes,
            'logs' => $logs,
        ]);
    }

    public function updateSettings(Request $request, TelegramNotificationService $service): RedirectResponse
    {
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'bot_token' => ['nullable', 'string', 'max:255'],
            'clear_token' => ['nullable', 'boolean'],
        ]);

        $setting = $service->getSetting();
        $updates = [
            'enabled' => (bool) $validated['enabled'],
        ];

        $rawToken = trim((string) ($validated['bot_token'] ?? ''));
        if (! empty($validated['clear_token'])) {
            $updates['bot_token'] = null;
            $updates['bot_username'] = null;
            $updates['bot_name'] = null;
            $updates['enabled'] = false;
        } elseif ($rawToken !== '') {
            $updates['bot_token'] = $rawToken;
        }

        $setting->update($updates);

        return back()->with('success', 'Telegram bot settings saved.');
    }

    public function detectGroups(TelegramNotificationService $service): RedirectResponse
    {
        $result = $service->detectGroups();

        if (! $result['ok']) {
            return back()->with('error', $result['error'] ?: 'Could not detect Telegram groups.');
        }

        $count = count($result['chats']);
        $botTag = $result['bot_username'] ? "@{$result['bot_username']}" : 'Telegram bot';
        $autoMsg = $result['auto_mapped'] > 0 ? " Auto-matched {$result['auto_mapped']} group(s)." : '';

        return back()->with(
            'success',
            $count > 0
                ? "Connected as {$botTag}. Detected {$count} group(s).{$autoMsg}"
                : "Connected as {$botTag}, but no group messages were found yet. Add the bot to each group and send /start inside each group first."
        );
    }

    public function updateRoutes(Request $request, TelegramNotificationService $service): RedirectResponse
    {
        $service->ensureDefaultRoutes();

        $validated = $request->validate([
            'routes' => ['required', 'array'],
            'routes.*.route_key' => ['required', 'string', 'max:60'],
            'routes.*.chat_id' => ['nullable', 'string', 'max:64'],
            'routes.*.chat_title' => ['nullable', 'string', 'max:150'],
            'routes.*.enabled' => ['required', 'boolean'],
        ]);

        $setting = $service->getSetting();
        $chatsById = collect($setting->last_detected_chats ?? [])->keyBy('chat_id');

        foreach ($validated['routes'] as $row) {
            $route = TelegramRoute::where('route_key', $row['route_key'])->first();
            if (! $route) {
                continue;
            }

            $chatId = trim((string) ($row['chat_id'] ?? ''));
            $chatTitle = trim((string) ($row['chat_title'] ?? ''));
            if ($chatId !== '' && $chatTitle === '' && $chatsById->has($chatId)) {
                $chatTitle = (string) ($chatsById->get($chatId)['title'] ?? '');
            }

            $route->update([
                'chat_id' => $chatId !== '' ? $chatId : null,
                'chat_title' => $chatId !== '' ? ($chatTitle !== '' ? $chatTitle : 'Custom Group') : null,
                'enabled' => (bool) $row['enabled'],
            ]);
        }

        return back()->with('success', 'Telegram area & group routing saved.');
    }

    public function testRoute(string $routeKey, TelegramNotificationService $service): RedirectResponse
    {
        $service->ensureDefaultRoutes();
        $route = TelegramRoute::where('route_key', $routeKey)->firstOrFail();

        $result = $service->sendTestMessage($route);

        return back()->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    public function testLatestOrder(TelegramNotificationService $service): RedirectResponse
    {
        $order = Order::query()
            ->with(['customer', 'personnel', 'items.plant'])
            ->latest('id')
            ->first();

        if (! $order) {
            return back()->with('error', 'No orders found yet to test.');
        }

        $result = $service->notifyNewOrder($order);

        return back()->with(
            $result['status'] === 'sent' ? 'success' : 'error',
            $result['message'],
        );
    }
}

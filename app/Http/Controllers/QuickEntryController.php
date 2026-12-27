<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Personnel;
use App\Models\Plant;
use App\Services\DuplicateCheckService;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class QuickEntryController extends Controller
{
    private const BICOL_ADDRESS_PRESETS = [
        'Albay, Legazpi',
        'Albay, Daraga',
        'Albay, Tabaco',
        'Albay, Ligao',
        'Albay, Guinobatan',
        'Albay, Camalig',
        'Albay, Polangui',
        'Albay, Oas',
        'Albay, Tiwi',
        'Albay, Bacacay',
        'Albay, Sto. Domingo',
        'Albay, Malinao',
        'Albay, Malilipot',
        'Albay, Manito',
        'Albay, Libon',
        'Albay, Jovellar',
        'Albay, Pio Duran',
        'Albay, Rapu-Rapu',
        'Camarines Sur, Naga',
        'Camarines Sur, Iriga',
        'Camarines Sur, Pili',
        'Camarines Sur, Baao',
        'Camarines Sur, Nabua',
        'Camarines Sur, Libmanan',
        'Camarines Sur, Sipocot',
        'Camarines Sur, Calabanga',
        'Camarines Sur, Goa',
        'Camarines Sur, Tigaon',
        'Camarines Sur, Partido',
        'Camarines Norte, Daet',
        'Camarines Norte, Labo',
        'Camarines Norte, Sta. Elena',
        'Camarines Norte, Basud',
        'Camarines Norte, Mercedes',
        'Camarines Norte, Paracale',
        'Sorsogon, Sorsogon City',
        'Sorsogon, Bulan',
        'Sorsogon, Irosin',
        'Sorsogon, Gubat',
        'Sorsogon, Pilar',
        'Sorsogon, Castilla',
        'Sorsogon, Casiguran',
        'Sorsogon, Juban',
        'Sorsogon, Matnog',
        'Sorsogon, Bulusan',
        'Sorsogon, Donsol',
        'Sorsogon, Magallanes',
        'Sorsogon, Barcelona',
        'Sorsogon, Prieto Diaz',
        'Sorsogon, Sta. Magdalena',
        'Catanduanes, Virac',
        'Catanduanes, Pandan',
        'Catanduanes, San Andres',
        'Masbate, Masbate City',
        'Masbate, Cataingan',
        'Masbate, Aroroy',
    ];

    public function index(): Response
    {
        $customers = Customer::query()
            ->select(['id', 'first_name', 'last_name', 'fb_name', 'contact_no', 'address', 'landmark'])
            ->orderByDesc('id')
            ->get()
            ->map(fn (Customer $c) => [
                'id' => $c->id,
                'first_name' => $c->first_name,
                'last_name' => $c->last_name,
                'fb_name' => $c->fb_name,
                'full_name' => $c->displayName(),
                'real_name' => $c->realName(),
                'secondary_name' => $c->secondaryName(),
                'contact_no' => $c->contact_no,
                'address' => $c->address,
                'landmark' => $c->landmark,
            ])
            ->values()
            ->all();

        $plants = Plant::query()
            ->with('classification:id,name')
            ->select(['id', 'classification_id', 'name', 'size', 'price', 'pickup_price', 'discounted_price', 'cost_price', 'stock_quantity'])
            ->orderBy('name')
            ->get()
            ->map(fn (Plant $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'size' => $p->size,
                'classification' => $p->classification?->name ?? 'Uncategorized',
                'price' => (float) $p->price,
                'pickup_price' => $p->pickup_price !== null ? (float) $p->pickup_price : null,
                'discounted_price' => $p->discounted_price !== null ? (float) $p->discounted_price : null,
                'cost_price' => $p->cost_price !== null ? (float) $p->cost_price : 0.0,
                'stock_quantity' => (int) $p->stock_quantity,
            ])
            ->values()
            ->all();

        $personnel = Personnel::query()
            ->select(['id', 'first_name', 'last_name', 'role', 'default_commission_rate', 'default_trip_fee', 'status'])
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get()
            ->map(fn (Personnel $p) => [
                'id' => $p->id,
                'name' => trim($p->first_name.' '.$p->last_name),
                'role' => $p->role ?? 'sales_handler',
                'default_commission_rate' => (float) ($p->default_commission_rate ?? 0.10),
                'default_trip_fee' => round((float) ($p->default_trip_fee ?? 0), 2),
                'status' => $p->status,
            ])
            ->values()
            ->all();

        $existingAddresses = collect($customers)
            ->pluck('address')
            ->map(fn ($addr) => trim((string) $addr))
            ->filter(fn ($addr) => $addr !== '' && strtoupper($addr) !== 'N/A');

        $addressSuggestions = collect(self::BICOL_ADDRESS_PRESETS)
            ->merge($existingAddresses)
            ->unique()
            ->sort()
            ->values()
            ->all();

        return Inertia::render('Orders/QuickEntry', [
            'customers' => $customers,
            'plants' => $plants,
            'personnel' => $personnel,
            'addressSuggestions' => $addressSuggestions,
        ]);
    }

    public function store(Request $request, OrderService $orderService, DuplicateCheckService $duplicates): JsonResponse
    {
        $rawItems = is_array($request->input('items')) ? $request->input('items') : [];
        $rawStatus = (string) ($request->input('status') ?? 'waiting_delivery');
        $willCreateOrder = count($rawItems) > 0 || in_array($rawStatus, ['will_pickup', 'will_order'], true);

        $validated = $request->validate([
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'full_name' => ['required_without_all:customer_id,fb_name', 'nullable', 'string', 'max:160'],
            'fb_name' => ['nullable', 'string', 'max:150'],
            'contact_no' => ['nullable', 'string', 'max:60'],
            'address' => ['nullable', 'string', 'max:255'],
            'landmark' => ['nullable', 'string', 'max:255'],
            'update_existing_customer' => ['nullable', 'boolean'],
            'confirm_duplicate' => ['nullable', 'boolean'],
            'confirm_duplicate_order' => ['nullable', 'boolean'],
            'items' => ['nullable', 'array'],
            'items.*.plant_id' => ['required_with:items', 'integer', 'exists:plants,id'],
            'items.*.quantity' => ['required_with:items', 'integer', 'min:1'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.item_discount' => ['nullable', 'numeric', 'min:0'],
            'items.*.is_freebie' => ['nullable', 'boolean'],
            'ordered_at' => ['nullable', 'string', 'max:30'],
            'status' => ['nullable', Rule::in(OrderController::STATUSES)],
            'price_type' => ['nullable', Rule::in(OrderController::PRICE_TYPES)],
            'order_discount' => ['nullable', 'numeric', 'min:0'],
            'shipping_fee' => ['nullable', 'numeric', 'min:0'],
            'personnel_id' => [$willCreateOrder ? 'required' : 'nullable', 'integer', 'exists:personnel,id'],
            'commission_rate' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'secondary_personnel_id' => [
                'nullable',
                'integer',
                'exists:personnel,id',
                function (string $attribute, mixed $value, \Closure $fail) use ($request): void {
                    $primaryId = $request->input('personnel_id');
                    if ($value !== null && $value !== '' && $primaryId !== null && $primaryId !== '' && (int) $value === (int) $primaryId) {
                        $fail('Choose two different staff members for this pick-up order.');
                    }
                },
            ],
            'secondary_commission_rate' => ['nullable', 'numeric', 'min:0', 'max:1'],
        ], [
            'personnel_id.required' => 'Please select a sales handler before creating an order.',
        ]);

        if (empty($validated['customer_id']) && empty($validated['confirm_duplicate'])) {
            $customerMatches = $duplicates->findDuplicateCustomers([
                'full_name' => $validated['full_name'] ?? null,
                'fb_name' => $validated['fb_name'] ?? null,
                'contact_no' => $validated['contact_no'] ?? null,
            ]);

            if ($customerMatches !== []) {
                $first = $customerMatches[0];
                $reasons = implode(' & ', $first['reasons']);

                return response()->json([
                    'duplicate_type' => 'customer',
                    'message' => "A matching customer already exists: {$first['full_name']} ({$reasons}). Pick the existing customer or save as a new record anyway.",
                    'matches' => $customerMatches,
                ], 409);
            }
        }

        if ($willCreateOrder && ! empty($validated['customer_id']) && empty($validated['confirm_duplicate_order'])) {
            $orderMatches = $duplicates->findRecentDuplicateOrders(
                (int) $validated['customer_id'],
                is_array($validated['items'] ?? null) ? $validated['items'] : [],
                (string) ($validated['price_type'] ?? 'retail'),
                (float) ($validated['order_discount'] ?? 0),
                (string) ($validated['status'] ?? 'waiting_delivery'),
                10,
                max(0.0, (float) ($validated['shipping_fee'] ?? 0)),
            );

            if ($orderMatches !== []) {
                $first = $orderMatches[0];

                return response()->json([
                    'duplicate_type' => 'order',
                    'message' => "Order #{$first['id']} ({$first['items_summary']}) was just saved {$first['created_at_human']} for this customer.",
                    'matches' => $orderMatches,
                ], 409);
            }
        }

        $result = DB::transaction(function () use ($validated, $orderService): array {
            $items = is_array($validated['items'] ?? null) ? $validated['items'] : [];
            $hasItems = count($items) > 0;
            $orderStatus = (string) ($validated['status'] ?? 'waiting_delivery');
            $shouldCreateOrder = $hasItems || in_array($orderStatus, ['will_pickup', 'will_order'], true);
            $normalizeOptional = static function (mixed $value): ?string {
                $trimmed = trim((string) ($value ?? ''));

                return ($trimmed === '' || strtoupper($trimmed) === 'N/A') ? null : $trimmed;
            };
            $isBlankOrNa = static function (mixed $value): bool {
                $trimmed = trim((string) ($value ?? ''));

                return $trimmed === '' || strtoupper($trimmed) === 'N/A';
            };

            $fbName = $normalizeOptional($validated['fb_name'] ?? null);
            $contact = $normalizeOptional($validated['contact_no'] ?? null);
            $address = $normalizeOptional($validated['address'] ?? null);
            $landmark = $normalizeOptional($validated['landmark'] ?? null);

            $rawFullName = trim((string) ($validated['full_name'] ?? ''));

            $customerCreated = false;
            if (! empty($validated['customer_id'])) {
                $customer = Customer::findOrFail((int) $validated['customer_id']);
                $updates = [];

                if (! empty($validated['update_existing_customer'])) {
                    if ($fbName !== null) {
                        $updates['fb_name'] = $fbName;
                    }
                    if ($rawFullName !== '') {
                        [$fn, $ln] = $this->splitFullName($rawFullName);
                        $updates['first_name'] = $fn;
                        $updates['last_name'] = $ln;
                    }
                    if ($contact !== null) {
                        $updates['contact_no'] = $contact;
                    }
                    if ($address !== null) {
                        $updates['address'] = $address;
                    }
                    if ($landmark !== null) {
                        $updates['landmark'] = $landmark;
                    }
                } else {
                    if ($isBlankOrNa($customer->fb_name) && $fbName !== null) {
                        $updates['fb_name'] = $fbName;
                    }
                    if ($customer->realName() === '' && $rawFullName !== '') {
                        [$fn, $ln] = $this->splitFullName($rawFullName);
                        $updates['first_name'] = $fn;
                        $updates['last_name'] = $ln;
                    }
                    if ($isBlankOrNa($customer->contact_no) && $contact !== null) {
                        $updates['contact_no'] = $contact;
                    }
                    if ($isBlankOrNa($customer->address) && $address !== null) {
                        $updates['address'] = $address;
                    }
                    if ($isBlankOrNa($customer->landmark) && $landmark !== null) {
                        $updates['landmark'] = $landmark;
                    }
                }

                if ($updates !== []) {
                    $customer->update($updates);
                    $customer->refresh();
                }
            } else {
                [$firstName, $lastName] = $rawFullName !== ''
                    ? $this->splitFullName($rawFullName)
                    : ['', ''];

                $customer = Customer::create([
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                    'fb_name' => $fbName ?? 'N/A',
                    'contact_no' => $contact ?? 'N/A',
                    'address' => $address ?? 'N/A',
                    'landmark' => $landmark ?? 'N/A',
                    'lead_status' => 'converted',
                ]);
                $customerCreated = true;
            }

            $customerPayload = [
                'id' => $customer->id,
                'first_name' => $customer->first_name,
                'last_name' => $customer->last_name,
                'fb_name' => $customer->fb_name,
                'full_name' => $customer->displayName(),
                'real_name' => $customer->realName(),
                'secondary_name' => $customer->secondaryName(),
                'contact_no' => $customer->contact_no,
                'address' => $customer->address,
                'landmark' => $customer->landmark,
            ];

            if (! $shouldCreateOrder) {
                return [
                    'mode' => 'customer_only',
                    'customer_created' => $customerCreated,
                    'customer' => $customerPayload,
                    'order' => null,
                ];
            }

            $rawDate = trim((string) ($validated['ordered_at'] ?? ''));
            $order = $orderService->createOrder([
                'customer_id' => $customer->id,
                'personnel_id' => $validated['personnel_id'] ?? null,
                'secondary_personnel_id' => $validated['secondary_personnel_id'] ?? null,
                'ordered_at' => $rawDate !== '' ? $rawDate : 'N/A',
                'status' => $orderStatus,
                'price_type' => $validated['price_type'] ?? 'retail',
                'order_discount' => $validated['order_discount'] ?? 0,
                'shipping_fee' => $validated['shipping_fee'] ?? 0,
                'commission_rate' => $validated['commission_rate'] ?? null,
                'secondary_commission_rate' => $validated['secondary_commission_rate'] ?? null,
                'items' => $items,
            ]);

            $order->load(['customer', 'personnel', 'secondaryPersonnel', 'items.plant']);
            $gross = (float) $order->items->sum(fn ($item) => (float) ($item->unit_price ?? $item->plant?->price ?? 0) * (int) $item->quantity);
            $cost = (float) $order->items->sum(fn ($item) => (float) ($item->cost_price ?? $item->plant?->cost_price ?? 0) * (int) $item->quantity);
            $discount = (float) ($order->order_discount ?? 0);
            $shippingFee = max(0.0, (float) ($order->shipping_fee ?? 0));
            $commission = (float) ($order->commission_amount ?? 0);
            $secondaryCommission = (float) ($order->secondary_commission_amount ?? 0);
            $totalCommission = round($commission + $secondaryCommission, 2);
            $netTotal = max(0.0, $gross - $discount) + $shippingFee;

            $orderPayload = [
                'id' => $order->id,
                'customer_id' => $order->customer_id,
                'customer_name' => $customerPayload['full_name'],
                'customer_real_name' => $customerPayload['secondary_name'],
                'customer_fb_name' => $customer->fb_name,
                'customer_contact' => $customer->contact_no,
                'customer_address' => $customer->address,
                'customer_landmark' => $customer->landmark,
                'personnel_id' => $order->personnel_id,
                'personnel_name' => $order->personnel ? trim($order->personnel->first_name.' '.$order->personnel->last_name) : null,
                'secondary_personnel_id' => $order->secondary_personnel_id,
                'secondary_personnel_name' => $order->secondaryPersonnel
                    ? trim($order->secondaryPersonnel->first_name.' '.$order->secondaryPersonnel->last_name)
                    : null,
                'ordered_at' => $order->ordered_at,
                'status' => $order->status,
                'price_type' => $order->price_type,
                'order_discount' => round($discount, 2),
                'shipping_fee' => round($shippingFee, 2),
                'commission_rate' => (float) $order->commission_rate,
                'commission_amount' => round($commission, 2),
                'secondary_commission_rate' => (float) ($order->secondary_commission_rate ?? 0),
                'secondary_commission_amount' => round($secondaryCommission, 2),
                'total_commission_amount' => $totalCommission,
                'gross_total' => round($gross, 2),
                'net_total' => round($netTotal, 2),
                'total_cost' => round($cost, 2),
                'net_profit' => round($netTotal - $cost - $totalCommission, 2),
                'items' => $order->items->map(function ($item): array {
                    $finalUnit = (float) ($item->unit_price ?? $item->plant?->price ?? 0);
                    $itemDisc = (float) ($item->item_discount ?? 0);

                    return [
                        'id' => $item->id,
                        'plant_id' => $item->plant_id,
                        'plant_name' => $item->plant?->name ?? 'Unknown Plant',
                        'plant_size' => $item->plant?->size,
                        'quantity' => (int) $item->quantity,
                        'unit_price' => $finalUnit,
                        'item_discount' => round($itemDisc, 2),
                        'is_freebie' => (bool) $item->is_freebie,
                        'base_unit_price' => round($finalUnit + $itemDisc, 2),
                        'cost_price' => (float) ($item->cost_price ?? $item->plant?->cost_price ?? 0),
                        'line_total' => round($finalUnit * (int) $item->quantity, 2),
                    ];
                })->values()->all(),
            ];

            return [
                'mode' => 'order',
                'customer_created' => $customerCreated,
                'customer' => $customerPayload,
                'order' => $orderPayload,
            ];
        });

        return response()->json($result, 201);
    }

    /**
     * Split a full name on its last whitespace token into [firstName, lastName].
     *
     * @return array{0: string, 1: ?string}
     */
    private function splitFullName(string $fullName): array
    {
        $clean = preg_replace('/\s+/', ' ', trim($fullName)) ?? '';
        if ($clean === '') {
            return ['Customer', null];
        }

        $lastSpace = strrpos($clean, ' ');
        if ($lastSpace === false) {
            return [$clean, null];
        }

        return [
            substr($clean, 0, $lastSpace),
            substr($clean, $lastSpace + 1),
        ];
    }
}

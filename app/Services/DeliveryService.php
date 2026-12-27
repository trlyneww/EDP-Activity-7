<?php

namespace App\Services;

use App\Models\Delivery;
use App\Models\DeliveryOrderItem;
use App\Models\DeliverySourcingItem;
use App\Models\Expense;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemLotAllocation;
use App\Models\Personnel;
use App\Models\Plant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeliveryService
{
    private const PROVINCE_ALIASES = [
        'albay' => 'Albay',
        'sorsogon' => 'Sorsogon',
        'camarines sur' => 'Camarines Sur',
        'cam sur' => 'Camarines Sur',
        'camsur' => 'Camarines Sur',
        'camarines norte' => 'Camarines Norte',
        'cam norte' => 'Camarines Norte',
        'camnorte' => 'Camarines Norte',
        'catanduanes' => 'Catanduanes',
        'masbate' => 'Masbate',
    ];

    /**
     * Canonical Bicol city/municipality catalog mapped to delivery area.
     * Each entry is [area, canonical municipality name, normalized aliases...].
     *
     * @var array<int, array{0: string, 1: string, 2?: array<int, string>}>
     */
    private const TOWN_CATALOG = [
        // Albay
        ['Albay', 'Bacacay'],
        ['Albay', 'Camalig'],
        ['Albay', 'Daraga'],
        ['Albay', 'Guinobatan'],
        ['Albay', 'Jovellar'],
        ['Albay', 'Legazpi City', ['legazpi']],
        ['Albay', 'Libon'],
        ['Albay', 'Ligao City', ['ligao']],
        ['Albay', 'Malilipot'],
        ['Albay', 'Malinao'],
        ['Albay', 'Manito'],
        ['Albay', 'Oas'],
        ['Albay', 'Pio Duran', ['pioduran']],
        ['Albay', 'Polangui'],
        ['Albay', 'Rapu-Rapu', ['rapu rapu', 'rapurapu']],
        ['Albay', 'Santo Domingo', ['sto domingo']],
        ['Albay', 'Tabaco City', ['tabaco']],
        ['Albay', 'Tiwi'],

        // Camarines Norte
        ['Camarines Norte', 'Basud'],
        ['Camarines Norte', 'Capalonga'],
        ['Camarines Norte', 'Daet'],
        ['Camarines Norte', 'Jose Panganiban'],
        ['Camarines Norte', 'Labo'],
        ['Camarines Norte', 'Mercedes'],
        ['Camarines Norte', 'Paracale'],
        ['Camarines Norte', 'San Lorenzo Ruiz'],
        ['Camarines Norte', 'San Vicente'],
        ['Camarines Norte', 'Santa Elena', ['sta elena']],
        ['Camarines Norte', 'Talisay'],
        ['Camarines Norte', 'Vinzons'],

        // Camarines Sur (Partido)
        ['Camarines Sur (Partido)', 'Caramoan'],
        ['Camarines Sur (Partido)', 'Garchitorena'],
        ['Camarines Sur (Partido)', 'Goa'],
        ['Camarines Sur (Partido)', 'Lagonoy'],
        ['Camarines Sur (Partido)', 'Partido'],
        ['Camarines Sur (Partido)', 'Presentacion'],
        ['Camarines Sur (Partido)', 'Sagñay', ['sagnay']],
        ['Camarines Sur (Partido)', 'San Jose'],
        ['Camarines Sur (Partido)', 'Siruma'],
        ['Camarines Sur (Partido)', 'Tigaon'],
        ['Camarines Sur (Partido)', 'Tinambac'],

        // Camarines Sur
        ['Camarines Sur', 'Baao'],
        ['Camarines Sur', 'Balatan'],
        ['Camarines Sur', 'Bato'],
        ['Camarines Sur', 'Bombon'],
        ['Camarines Sur', 'Buhi'],
        ['Camarines Sur', 'Bula'],
        ['Camarines Sur', 'Cabusao'],
        ['Camarines Sur', 'Calabanga'],
        ['Camarines Sur', 'Camaligan'],
        ['Camarines Sur', 'Canaman'],
        ['Camarines Sur', 'Del Gallego'],
        ['Camarines Sur', 'Gainza'],
        ['Camarines Sur', 'Iriga City', ['iriga']],
        ['Camarines Sur', 'Libmanan'],
        ['Camarines Sur', 'Lupi'],
        ['Camarines Sur', 'Magarao'],
        ['Camarines Sur', 'Milaor'],
        ['Camarines Sur', 'Minalabac'],
        ['Camarines Sur', 'Nabua'],
        ['Camarines Sur', 'Naga City', ['naga']],
        ['Camarines Sur', 'Ocampo'],
        ['Camarines Sur', 'Pamplona'],
        ['Camarines Sur', 'Pasacao'],
        ['Camarines Sur', 'Pili'],
        ['Camarines Sur', 'Ragay'],
        ['Camarines Sur', 'San Fernando'],
        ['Camarines Sur', 'Sipocot'],

        // Catanduanes
        ['Catanduanes', 'Bagamanoc'],
        ['Catanduanes', 'Baras'],
        ['Catanduanes', 'Bato'],
        ['Catanduanes', 'Caramoran'],
        ['Catanduanes', 'Gigmoto'],
        ['Catanduanes', 'Pandan'],
        ['Catanduanes', 'Panganiban'],
        ['Catanduanes', 'San Andres'],
        ['Catanduanes', 'San Miguel'],
        ['Catanduanes', 'Viga'],
        ['Catanduanes', 'Virac'],

        // Masbate
        ['Masbate', 'Aroroy'],
        ['Masbate', 'Baleno'],
        ['Masbate', 'Balud'],
        ['Masbate', 'Batuan'],
        ['Masbate', 'Cataingan'],
        ['Masbate', 'Cawayan'],
        ['Masbate', 'Claveria'],
        ['Masbate', 'Dimasalang'],
        ['Masbate', 'Esperanza'],
        ['Masbate', 'Mandaon'],
        ['Masbate', 'Masbate City', ['masbate city']],
        ['Masbate', 'Milagros'],
        ['Masbate', 'Mobo'],
        ['Masbate', 'Monreal'],
        ['Masbate', 'Palanas'],
        ['Masbate', 'Pio V. Corpuz', ['pio v corpuz']],
        ['Masbate', 'Placer'],
        ['Masbate', 'San Fernando'],
        ['Masbate', 'San Jacinto'],
        ['Masbate', 'San Pascual'],
        ['Masbate', 'Uson'],

        // Sorsogon
        ['Sorsogon', 'Barcelona'],
        ['Sorsogon', 'Bulan'],
        ['Sorsogon', 'Bulusan'],
        ['Sorsogon', 'Casiguran'],
        ['Sorsogon', 'Castilla'],
        ['Sorsogon', 'Donsol'],
        ['Sorsogon', 'Gubat'],
        ['Sorsogon', 'Irosin'],
        ['Sorsogon', 'Juban'],
        ['Sorsogon', 'Magallanes'],
        ['Sorsogon', 'Matnog'],
        ['Sorsogon', 'Pilar'],
        ['Sorsogon', 'Prieto Diaz'],
        ['Sorsogon', 'Santa Magdalena', ['sta magdalena']],
        ['Sorsogon', 'Sorsogon City', ['sorsogon city']],
    ];

    /** @var array<int, array{area: string, name: string, token: string}>|null */
    private static ?array $compiledTownIndex = null;

    public function __construct(
        private readonly OrderService $orderService,
        private readonly StockLotService $stockLots,
        private readonly ExpenseService $expenseService,
    ) {
    }

    /**
     * Resolve customer address into a primary delivery area, canonical municipality, and N/A flag.
     *
     * @return array{area: string, municipality: string, is_na: bool}
     */
    public function resolveLocation(?string $address): array
    {
        $raw = $this->repairMojibake(trim((string) $address));
        if ($raw === '' || strtoupper($raw) === 'N/A') {
            return [
                'area' => 'Other',
                'municipality' => 'Unspecified (N/A)',
                'is_na' => true,
            ];
        }

        $parts = array_values(array_filter(array_map('trim', explode(',', $raw)), fn (string $v) => $v !== ''));
        if ($parts === []) {
            return [
                'area' => 'Other',
                'municipality' => 'Unspecified (N/A)',
                'is_na' => true,
            ];
        }

        $explicitProvince = null;
        $muniCandidate = null;

        $firstProvince = $this->matchProvinceAlias($parts[0]);
        $secondProvince = isset($parts[1]) ? $this->matchProvinceAlias($parts[1]) : null;

        if ($firstProvince !== null) {
            $explicitProvince = $firstProvince;
            $muniCandidate = $parts[1] ?? null;
        } elseif ($secondProvince !== null) {
            $explicitProvince = $secondProvince;
            $muniCandidate = $parts[0];
        } else {
            if ($this->matchTownEntry($parts[0], null) !== null) {
                $muniCandidate = $parts[0];
            } elseif (isset($parts[1]) && $this->matchTownEntry($parts[1], null) !== null) {
                $muniCandidate = $parts[1];
            } else {
                $muniCandidate = $parts[0];
            }
        }

        if ($muniCandidate === null || strtoupper($muniCandidate) === 'N/A') {
            return [
                'area' => $explicitProvince ?? 'Other',
                'municipality' => $explicitProvince ?? 'Unspecified (N/A)',
                'is_na' => $explicitProvince === null,
            ];
        }

        // Handle compound slash entries like "Sipocot / Albay" or "Ocampo / Iriga"
        if (str_contains($muniCandidate, '/')) {
            $slashParts = array_values(array_filter(array_map('trim', explode('/', $muniCandidate)), fn (string $v) => $v !== ''));
            if (count($slashParts) >= 2) {
                $firstTown = $this->matchTownEntry($slashParts[0], $explicitProvince);
                $secondIsProvince = $this->matchProvinceAlias($slashParts[1]) !== null;
                if ($secondIsProvince && $firstTown !== null) {
                    return [
                        'area' => $firstTown['area'],
                        'municipality' => $firstTown['name'],
                        'is_na' => false,
                    ];
                }
                $anyTown = $firstTown ?? $this->matchTownEntry($slashParts[1], $explicitProvince);
                if ($anyTown !== null) {
                    return [
                        'area' => $anyTown['area'],
                        'municipality' => implode(' / ', $slashParts),
                        'is_na' => false,
                    ];
                }
            }
        }

        // Match strictly against the municipality segment so barangay names in $parts[2+] never hijack the province/area.
        $matchedTown = $this->matchTownEntry($muniCandidate, $explicitProvince);
        if ($matchedTown !== null) {
            return [
                'area' => $matchedTown['area'],
                'municipality' => $matchedTown['name'],
                'is_na' => false,
            ];
        }

        if ($explicitProvince !== null) {
            return [
                'area' => $explicitProvince,
                'municipality' => $this->formatFallbackMunicipality($muniCandidate),
                'is_na' => false,
            ];
        }

        // Single-segment freeform fallback (province alias first, then unambiguous town)
        $fullNormalized = $this->normalizeGeoToken($raw);
        foreach (self::PROVINCE_ALIASES as $alias => $provinceName) {
            if ($this->containsTown($fullNormalized, $alias)) {
                return [
                    'area' => $provinceName,
                    'municipality' => $this->formatFallbackMunicipality($muniCandidate),
                    'is_na' => false,
                ];
            }
        }

        return [
            'area' => 'Other',
            'municipality' => $this->formatFallbackMunicipality($muniCandidate),
            'is_na' => false,
        ];
    }

    /**
     * Repair common double-encoded UTF-8 sequences (e.g. "SagÃ±ay" -> "Sagñay").
     */
    private function repairMojibake(string $value): string
    {
        if (! str_contains($value, 'Ã') && ! str_contains($value, 'Â')) {
            return $value;
        }

        $converted = @iconv('UTF-8', 'ISO-8859-1//IGNORE', $value);
        if ($converted !== false && mb_check_encoding($converted, 'UTF-8')) {
            return $converted;
        }

        return strtr($value, [
            'Ã±' => 'ñ',
            'Ã‘' => 'Ñ',
            'Ã¡' => 'á',
            'Ã©' => 'é',
            'Ã­' => 'í',
            'Ã³' => 'ó',
            'Ãº' => 'ú',
        ]);
    }

    private function normalizeGeoToken(string $value): string
    {
        $repaired = $this->repairMojibake($value);
        $ascii = strtr($repaired, [
            'ñ' => 'n', 'Ñ' => 'n',
            'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a', 'Á' => 'a', 'À' => 'a',
            'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e', 'É' => 'e', 'È' => 'e',
            'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i', 'Í' => 'i', 'Ì' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o', 'Ó' => 'o', 'Ò' => 'o',
            'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u', 'Ú' => 'u', 'Ù' => 'u',
        ]);

        $lower = mb_strtolower($ascii);
        $lower = (string) preg_replace('/\bsta\.?\b/', 'santa', $lower);
        $lower = (string) preg_replace('/\bsto\.?\b/', 'santo', $lower);
        $lower = (string) preg_replace('/[.,()]+/', ' ', $lower);
        $lower = (string) preg_replace('/\s+/', ' ', $lower);

        return trim($lower);
    }

    private function matchProvinceAlias(string $segment): ?string
    {
        $norm = $this->normalizeGeoToken($segment);

        return self::PROVINCE_ALIASES[$norm] ?? null;
    }

    /**
     * @return array{area: string, name: string, token: string}|null
     */
    private function matchTownEntry(string $segment, ?string $preferredProvince): ?array
    {
        $norm = $this->normalizeGeoToken($segment);
        if ($norm === '') {
            return null;
        }

        $index = self::compiledTownIndex();
        $matchesPreferredProvince = static function (string $area, ?string $province): bool {
            if ($province === null) {
                return false;
            }

            return $area === $province
                || ($province === 'Camarines Sur' && $area === 'Camarines Sur (Partido)');
        };

        // 1. Exact match (prefer matching province first)
        $exactOther = null;
        foreach ($index as $entry) {
            if ($entry['token'] !== $norm) {
                continue;
            }
            if ($matchesPreferredProvince($entry['area'], $preferredProvince)) {
                return $entry;
            }
            if ($exactOther === null) {
                $exactOther = $entry;
            }
        }
        if ($exactOther !== null) {
            return $exactOther;
        }

        // 2. Prefix match (longest token first) for entries like "Labo Police Station" or "Sorsogon City (Sentro)"
        $prefixOther = null;
        foreach ($index as $entry) {
            if (! str_starts_with($norm, $entry['token'].' ')) {
                continue;
            }
            if ($matchesPreferredProvince($entry['area'], $preferredProvince)) {
                return $entry;
            }
            if ($prefixOther === null) {
                $prefixOther = $entry;
            }
        }

        return $prefixOther;
    }

    /**
     * @return array<int, array{area: string, name: string, token: string}>
     */
    private static function compiledTownIndex(): array
    {
        if (self::$compiledTownIndex !== null) {
            return self::$compiledTownIndex;
        }

        $entries = [];
        foreach (self::TOWN_CATALOG as $row) {
            $area = $row[0];
            $canonical = $row[1];
            $aliases = $row[2] ?? [];
            $tokens = array_unique(array_merge([mb_strtolower(strtr($canonical, ['ñ' => 'n', 'Ñ' => 'n']))], $aliases));

            foreach ($tokens as $tok) {
                $cleanTok = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[.,()]+/', ' ', mb_strtolower($tok))));
                if ($cleanTok === '') {
                    continue;
                }
                $entries[] = [
                    'area' => $area,
                    'name' => $canonical,
                    'token' => $cleanTok,
                ];
            }
        }

        usort($entries, static fn (array $a, array $b): int => strlen($b['token']) <=> strlen($a['token']));

        self::$compiledTownIndex = $entries;

        return self::$compiledTownIndex;
    }

    private function formatFallbackMunicipality(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed !== '' && $trimmed === mb_strtolower($trimmed)) {
            return mb_convert_case($trimmed, MB_CASE_TITLE, 'UTF-8');
        }

        return $trimmed;
    }

    private function containsTown(string $haystack, string $town): bool
    {
        return (bool) preg_match('/\b'.preg_quote($town, '/').'\b/i', $haystack);
    }

    /**
     * Summarize unbatched orders for the Delivery Scheduler planner.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getPlannerOrders(): array
    {
        return Order::query()
            ->whereNull('delivery_id')
            ->where('status', '!=', 'cancelled')
            ->with([
                'customer:id,first_name,last_name,fb_name,contact_no,address,landmark',
                'personnel:id,first_name,last_name,role,default_commission_rate',
                'secondaryPersonnel:id,first_name,last_name,role,default_commission_rate',
                'items.plant:id,name,price,cost_price,stock_quantity',
            ])
            ->orderByDesc('id')
            ->get()
            ->map(fn (Order $order) => $this->summarizeOrder($order, true))
            ->values()
            ->all();
    }

    /**
     * List all scheduled and completed delivery trips with aggregated load sheets and order summaries.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listDeliveries(): array
    {
        return Delivery::query()
            ->where('status', '!=', 'cancelled')
            ->with([
                'personnel:id,first_name,last_name,role,default_trip_fee',
                'sourcingItems.supplier:id,name',
                'sourcingItems.plant:id,name',
                'orders.customer:id,first_name,last_name,fb_name,contact_no,address,landmark',
                'orders.personnel:id,first_name,last_name,role,default_commission_rate',
                'orders.secondaryPersonnel:id,first_name,last_name,role,default_commission_rate',
                'orders.items.plant:id,name,size,price,cost_price,stock_quantity',
                'deliveryOrderItems.order.customer:id,first_name,last_name,fb_name,contact_no,address,landmark',
                'deliveryOrderItems.order.personnel:id,first_name,last_name,role,default_commission_rate',
                'deliveryOrderItems.order.secondaryPersonnel:id,first_name,last_name,role,default_commission_rate',
                'deliveryOrderItems.order.items.plant:id,name,size,price,cost_price,stock_quantity',
                'deliveryOrderItems.orderItem:id,quantity,delivered_quantity,item_discount,is_freebie',
                'deliveryOrderItems.plant:id,name,size,price,cost_price,stock_quantity',
                'expenses.category:id,name',
                'expenses.user:id,name,username',
                'plantLosses.items.plant:id,name,size',
                'plantLosses.user:id,name,username',
            ])
            ->orderByDesc('delivery_date')
            ->orderByDesc('id')
            ->get()
            ->map(function (Delivery $delivery): array {
                $useTripItems = $delivery->status === 'completed' && $delivery->deliveryOrderItems->isNotEmpty();

                if ($useTripItems) {
                    $grouped = $delivery->deliveryOrderItems->groupBy('order_id');
                    $orders = $grouped
                        ->map(function ($tripItems) use ($delivery): array {
                            /** @var Order $ord */
                            $ord = $tripItems->first()->order;

                            return $this->summarizeDeliveryOrder($ord, $tripItems, $delivery);
                        })
                        ->values()
                        ->all();
                } else {
                    $orders = $delivery->orders
                        ->map(fn (Order $order) => $this->summarizeOrder($order, $delivery->status !== 'completed'))
                        ->values()
                        ->all();
                }

                $sourcingByPlant = [];
                $sourcingList = [];
                $totalSourcingCost = 0.0;

                foreach ($delivery->sourcingItems as $src) {
                    $totalSourcingCost += (float) $src->line_total;
                    $entry = [
                        'id' => $src->id,
                        'plant_id' => $src->plant_id,
                        'plant_name' => $src->plant?->name ?? "Plant #{$src->plant_id}",
                        'supplier_id' => $src->supplier_id,
                        'supplier_name' => $src->supplier?->name ?? "Supplier #{$src->supplier_id}",
                        'quantity' => (int) $src->quantity,
                        'unit_cost' => round((float) $src->unit_cost, 2),
                        'line_total' => round((float) $src->line_total, 2),
                        'notes' => $src->notes,
                    ];
                    $sourcingList[] = $entry;
                    $sourcingByPlant[(int) $src->plant_id][] = $entry;
                }

                $loadMap = [];
                $totalPlants = 0;
                $totalRevenue = 0.0;
                $totalPlantCost = 0.0;

                foreach ($orders as $ord) {
                    $totalRevenue += (float) $ord['net_total'];
                    $totalPlantCost += (float) $ord['total_cost'];
                    foreach ($ord['items'] as $item) {
                        $qty = $useTripItems
                            ? (int) $item['quantity']
                            : (int) ($item['remaining_quantity'] ?? $item['quantity']);
                        $totalPlants += $qty;
                        $pid = (int) $item['plant_id'];
                        if (! isset($loadMap[$pid])) {
                            $currentStock = (int) $item['stock_quantity'];
                            $srcEntries = $sourcingByPlant[$pid] ?? [];
                            $srcQtySum = (int) array_sum(array_column($srcEntries, 'quantity'));
                            $srcLineSum = round((float) array_sum(array_column($srcEntries, 'line_total')), 2);
                            $loadMap[$pid] = [
                                'plant_id' => $pid,
                                'plant_name' => $item['plant_name'],
                                'needed_qty' => 0,
                                'current_stock' => $currentStock,
                                'shortage_qty' => 0,
                                'own_cost_price' => (float) ($item['own_cost_price'] ?? $item['cost_price'] ?? 0),
                                'sources' => $srcEntries,
                                'sourced_qty' => $srcQtySum,
                                'supplier_id' => count($srcEntries) === 1 ? $srcEntries[0]['supplier_id'] : null,
                                'supplier_name' => count($srcEntries) === 1
                                    ? $srcEntries[0]['supplier_name']
                                    : (count($srcEntries) > 1 ? count($srcEntries).' suppliers' : null),
                                'sourcing_unit_cost' => $srcQtySum > 0 ? round($srcLineSum / $srcQtySum, 2) : null,
                                'sourcing_line_total' => $srcLineSum,
                            ];
                        }
                        $loadMap[$pid]['needed_qty'] += $qty;
                        $loadMap[$pid]['shortage_qty'] = max(0, $loadMap[$pid]['needed_qty'] - $loadMap[$pid]['current_stock']);
                    }
                }

                $loadSheet = array_values($loadMap);
                usort($loadSheet, fn ($a, $b) => $b['needed_qty'] <=> $a['needed_qty']);

                $sheet = $this->buildTripRevenueSheet($delivery);

                $linkedLosses = $delivery->plantLosses->where('location', 'delivery');
                $plantLossesCost = round((float) $linkedLosses->sum('total_cost'), 2);
                $plantLossesUnits = (int) $linkedLosses->sum('total_units');

                $driverFee = round((float) ($delivery->driver_fee ?? 0), 2);
                $otherExpenses = round((float) ($delivery->other_expenses ?? 0), 2);
                $totalDeliveryCosts = round($driverFee + $otherExpenses, 2);
                $grossProfitBeforeDelivery = round($totalRevenue - $totalPlantCost, 2);
                $totalProfit = round($totalRevenue - $totalPlantCost - $totalDeliveryCosts - $plantLossesCost, 2);

                return [
                    'id' => $delivery->id,
                    'delivery_date' => $delivery->delivery_date,
                    'area' => $delivery->area,
                    'personnel_id' => $delivery->personnel_id,
                    'personnel_name' => $delivery->personnel
                        ? trim($delivery->personnel->first_name.' '.$delivery->personnel->last_name)
                        : null,
                    'driver_role' => $delivery->personnel?->role,
                    'driver_fee' => $driverFee,
                    'other_expenses' => $otherExpenses,
                    'plant_losses_cost' => $plantLossesCost,
                    'plant_losses_units' => $plantLossesUnits,
                    'total_delivery_costs' => $totalDeliveryCosts,
                    'status' => $delivery->status,
                    'notes' => $delivery->notes,
                    'completed_at' => $delivery->completed_at?->toDateTimeString(),
                    'orders_count' => count($orders),
                    'total_plants' => $totalPlants,
                    'total_revenue' => round($totalRevenue, 2),
                    'total_shipping_fees' => round((float) ($sheet['totals']['total_shipping_fees'] ?? 0), 2),
                    'gross_profit_before_delivery' => $grossProfitBeforeDelivery,
                    'total_profit' => $totalProfit,
                    'total_sourcing_cost' => round($totalSourcingCost, 2),
                    'sourcing_items' => $sourcingList,
                    'load_sheet' => $loadSheet,
                    'revenue_sheet' => $sheet['rows'],
                    'revenue_sheet_totals' => $sheet['totals'],
                    'source_subtotals' => $sheet['source_subtotals'],
                    'expenses' => $delivery->expenses
                        ->sortByDesc('id')
                        ->sortByDesc('expense_date')
                        ->map(fn (Expense $e): array => [
                            'id' => $e->id,
                            'expense_date' => $e->expense_date,
                            'expense_category_id' => $e->expense_category_id,
                            'category_name' => $e->category?->name ?? 'Other',
                            'amount' => round((float) $e->amount, 2),
                            'description' => $e->description,
                            'logged_by' => $e->user?->name ?? $e->user?->username,
                        ])
                        ->values()
                        ->all(),
                    'plant_losses' => $linkedLosses
                        ->sortByDesc('id')
                        ->sortByDesc('lost_at')
                        ->map(fn ($loss): array => [
                            'id' => $loss->id,
                            'lost_at' => $loss->lost_at,
                            'total_units' => (int) $loss->total_units,
                            'total_cost' => round((float) $loss->total_cost, 2),
                            'notes' => $loss->notes,
                            'logged_by' => $loss->user?->name ?? $loss->user?->username,
                            'items_summary' => $loss->items
                                ->map(fn ($li) => "{$li->quantity}× ".($li->plant?->name ?? "Plant #{$li->plant_id}"))
                                ->implode(', '),
                        ])
                        ->values()
                        ->all(),
                    'orders' => $orders,
                ];
            })
            ->values()
            ->all();
    }

    public function createDelivery(array $data): Delivery
    {
        return DB::transaction(function () use ($data): Delivery {
            $orderIds = array_values(array_unique(array_map('intval', $data['order_ids'])));
            $orders = Order::query()
                ->with('items.plant')
                ->whereIn('id', $orderIds)
                ->whereNull('delivery_id')
                ->where('status', '!=', 'cancelled')
                ->get();

            if ($orders->isEmpty()) {
                throw ValidationException::withMessages([
                    'order_ids' => 'Select at least one unassigned order for this delivery.',
                ]);
            }

            $status = (string) ($data['status'] ?? 'scheduled');
            $personnelId = ! empty($data['personnel_id']) ? (int) $data['personnel_id'] : null;
            $driver = $personnelId ? Personnel::find($personnelId) : null;

            $driverFee = array_key_exists('driver_fee', $data) && $data['driver_fee'] !== null && $data['driver_fee'] !== ''
                ? round(max(0.0, (float) $data['driver_fee']), 2)
                : ($status === 'completed' && $driver
                    ? ((float) $driver->default_trip_fee > 0
                        ? (float) $driver->default_trip_fee
                        : ($driver->role === 'driver' ? Personnel::DEFAULT_DRIVER_TRIP_FEE : 0.0))
                    : 0.0);
            $hasExpensesPayload = array_key_exists('expenses', $data) && is_array($data['expenses']);
            $expenseItems = $hasExpensesPayload ? $this->normalizeExpenseItems($data['expenses']) : [];
            $otherExpenses = $hasExpensesPayload
                ? round((float) array_sum(array_column($expenseItems, 'amount')), 2)
                : (isset($data['other_expenses']) && $data['other_expenses'] !== ''
                    ? round(max(0.0, (float) $data['other_expenses']), 2)
                    : 0.0);

            $delivery = Delivery::create([
                'delivery_date' => (string) $data['delivery_date'],
                'area' => (string) $data['area'],
                'personnel_id' => $personnelId,
                'driver_fee' => $driverFee,
                'other_expenses' => $otherExpenses,
                'status' => $status,
                'notes' => $data['notes'] ?? null,
                'completed_at' => $status === 'completed' ? now() : null,
            ]);

            if ($hasExpensesPayload) {
                foreach ($expenseItems as $row) {
                    Expense::create([
                        'expense_date' => (string) $data['delivery_date'],
                        'expense_category_id' => $row['expense_category_id'],
                        'delivery_id' => $delivery->id,
                        'user_id' => auth()->id(),
                        'amount' => $row['amount'],
                        'description' => $row['description'],
                    ]);
                }
            } elseif ($otherExpenses > 0) {
                Expense::create([
                    'expense_date' => (string) $data['delivery_date'],
                    'expense_category_id' => $this->expenseService->getOtherCategoryId(),
                    'delivery_id' => $delivery->id,
                    'user_id' => auth()->id(),
                    'amount' => $otherExpenses,
                    'description' => 'Trip expense',
                ]);
            }

            foreach ($orders as $order) {
                $updates = ['delivery_id' => $delivery->id];
                if ($status !== 'completed' && $order->status === 'will_order') {
                    $updates['status'] = 'waiting_delivery';
                }
                $order->update($updates);
            }

            if (! empty($data['sourcing']) && is_array($data['sourcing'])) {
                $this->syncSourcing($delivery, $data['sourcing']);
            }

            if ($status === 'completed') {
                $deliveredMap = $this->normalizeDeliveredItemsMap($data['delivered_items'] ?? null);
                $skipStockDeduction = (bool) ($data['skip_stock_deduction'] ?? false);
                $this->finalizeAndCompleteDelivery($delivery, $deliveredMap, $skipStockDeduction);
            }

            return $delivery->fresh(['personnel', 'orders', 'sourcingItems.supplier']);
        });
    }

    public function updateSourcing(Delivery $delivery, array $sourcingRows): Delivery
    {
        return DB::transaction(function () use ($delivery, $sourcingRows): Delivery {
            if ($delivery->status === 'completed') {
                throw ValidationException::withMessages([
                    'delivery' => 'Cannot modify supplier sourcing on a completed delivery trip.',
                ]);
            }

            $this->syncSourcing($delivery, $sourcingRows);

            return $delivery->fresh(['personnel', 'orders', 'sourcingItems.supplier']);
        });
    }

    public function completeDelivery(
        Delivery $delivery,
        ?int $personnelId = null,
        ?string $deliveryDate = null,
        ?array $sourcingRows = null,
        ?float $driverFee = null,
        ?float $otherExpenses = null,
        ?array $deliveredItems = null,
        bool $skipStockDeduction = false,
        ?array $expenseItems = null,
    ): Delivery {
        return DB::transaction(function () use ($delivery, $personnelId, $deliveryDate, $sourcingRows, $driverFee, $otherExpenses, $deliveredItems, $skipStockDeduction, $expenseItems): Delivery {
            $effectivePersonnelId = $personnelId ?? $delivery->personnel_id;
            $driver = $effectivePersonnelId ? Personnel::find($effectivePersonnelId) : null;

            $effectiveDriverFee = $driverFee !== null
                ? round(max(0.0, $driverFee), 2)
                : ((float) $delivery->driver_fee > 0
                    ? (float) $delivery->driver_fee
                    : ($driver
                        ? ((float) $driver->default_trip_fee > 0
                            ? (float) $driver->default_trip_fee
                            : ($driver->role === 'driver' ? Personnel::DEFAULT_DRIVER_TRIP_FEE : 0.0))
                        : 0.0));
            $effectiveDate = $deliveryDate ?: $delivery->delivery_date;
            if ($expenseItems !== null) {
                $normalizedExpenses = $this->normalizeExpenseItems($expenseItems);
                $delivery->expenses()->delete();
                foreach ($normalizedExpenses as $row) {
                    Expense::create([
                        'expense_date' => $effectiveDate,
                        'expense_category_id' => $row['expense_category_id'],
                        'delivery_id' => $delivery->id,
                        'user_id' => auth()->id(),
                        'amount' => $row['amount'],
                        'description' => $row['description'],
                    ]);
                }
                $effectiveOtherExpenses = round((float) array_sum(array_column($normalizedExpenses, 'amount')), 2);
            } else {
                $existingItemized = round((float) $delivery->expenses()->sum('amount'), 2);
                if ($otherExpenses !== null && $otherExpenses > 0) {
                    $roundedInput = round(max(0.0, $otherExpenses), 2);
                    if ($existingItemized <= 0) {
                        Expense::create([
                            'expense_date' => $effectiveDate,
                            'expense_category_id' => $this->expenseService->getOtherCategoryId(),
                            'delivery_id' => $delivery->id,
                            'user_id' => auth()->id(),
                            'amount' => $roundedInput,
                            'description' => 'Trip expense',
                        ]);
                        $effectiveOtherExpenses = $roundedInput;
                    } elseif ($roundedInput > $existingItemized) {
                        Expense::create([
                            'expense_date' => $effectiveDate,
                            'expense_category_id' => $this->expenseService->getOtherCategoryId(),
                            'delivery_id' => $delivery->id,
                            'user_id' => auth()->id(),
                            'amount' => round($roundedInput - $existingItemized, 2),
                            'description' => 'Additional trip expense',
                        ]);
                        $effectiveOtherExpenses = $roundedInput;
                    } else {
                        $effectiveOtherExpenses = $existingItemized;
                    }
                } else {
                    $effectiveOtherExpenses = $existingItemized > 0
                        ? $existingItemized
                        : (float) ($delivery->other_expenses ?? 0.0);
                }
            }

            $delivery->update([
                'personnel_id' => $effectivePersonnelId,
                'driver_fee' => $effectiveDriverFee,
                'other_expenses' => $effectiveOtherExpenses,
                'delivery_date' => $effectiveDate,
                'status' => 'completed',
                'completed_at' => now(),
            ]);

            if ($sourcingRows !== null) {
                $this->syncSourcing($delivery, $sourcingRows);
            }

            $deliveredMap = $this->normalizeDeliveredItemsMap($deliveredItems);
            $this->finalizeAndCompleteDelivery($delivery, $deliveredMap, $skipStockDeduction);

            return $delivery->fresh(['personnel', 'orders', 'sourcingItems.supplier', 'deliveryOrderItems']);
        });
    }

    /**
     * Record and complete a dedicated single-order delivery trip directly from the Orders List.
     *
     * @param  array<string, mixed>  $data
     */
    public function completeSingleOrderDelivery(Order $order, array $data): Delivery
    {
        return DB::transaction(function () use ($order, $data): Delivery {
            $order->load('customer', 'items.plant', 'delivery');

            if ($order->items->isEmpty()) {
                throw ValidationException::withMessages([
                    'order' => 'Add at least one plant item before marking this order delivered.',
                ]);
            }

            if ($order->status === 'cancelled') {
                $order->update(['status' => 'waiting_delivery']);
            }

            $deliveryDate = trim((string) ($data['delivery_date'] ?? '')) ?: now()->toDateString();
            $area = trim((string) ($data['area'] ?? '')) ?: $this->resolveLocation($order->customer?->address)['area'];
            $personnelId = ! empty($data['personnel_id']) ? (int) $data['personnel_id'] : null;
            $driverFee = isset($data['driver_fee']) && $data['driver_fee'] !== ''
                ? round(max(0.0, (float) $data['driver_fee']), 2)
                : 0.0;
            $otherExpenses = isset($data['other_expenses']) && $data['other_expenses'] !== ''
                ? round(max(0.0, (float) $data['other_expenses']), 2)
                : 0.0;
            $notes = isset($data['notes']) && trim((string) $data['notes']) !== ''
                ? trim((string) $data['notes'])
                : null;
            $sourcingRows = ! empty($data['sourcing']) && is_array($data['sourcing'])
                ? $data['sourcing']
                : null;
            $hasExpensesPayload = array_key_exists('expenses', $data) && is_array($data['expenses']);
            $skipStockDeduction = (bool) ($data['skip_stock_deduction'] ?? false);

            if ($order->delivery_id !== null && $order->delivery?->status === 'scheduled') {
                $linkedCount = Order::query()
                    ->where('delivery_id', $order->delivery_id)
                    ->count();

                if ($linkedCount === 1) {
                    $order->delivery->update([
                        'area' => $area,
                        'notes' => $notes ?? $order->delivery->notes,
                    ]);

                    return $this->completeDelivery(
                        $order->delivery,
                        $personnelId,
                        $deliveryDate,
                        $sourcingRows,
                        $driverFee,
                        $otherExpenses,
                        null,
                        $skipStockDeduction,
                        $hasExpensesPayload ? $data['expenses'] : null,
                    );
                }

                // Detach only this order so remaining orders stay on the scheduled trip.
                $order->update(['delivery_id' => null]);
            }

            $createPayload = [
                'delivery_date' => $deliveryDate,
                'area' => $area,
                'personnel_id' => $personnelId,
                'driver_fee' => $driverFee,
                'other_expenses' => $otherExpenses,
                'status' => 'completed',
                'skip_stock_deduction' => $skipStockDeduction,
                'notes' => $notes,
                'order_ids' => [$order->id],
                'sourcing' => $sourcingRows ?? [],
            ];
            if ($hasExpensesPayload) {
                $createPayload['expenses'] = $data['expenses'];
            }

            return $this->createDelivery($createPayload);
        });
    }

    /**
     * @return array<int, array{expense_category_id: int, amount: float, description: ?string}>
     */
    private function normalizeExpenseItems(?array $rows): array
    {
        if (! is_array($rows) || $rows === []) {
            return [];
        }

        $normalized = [];
        foreach ($rows as $row) {
            $categoryId = (int) ($row['expense_category_id'] ?? 0);
            $amount = round(max(0.0, (float) ($row['amount'] ?? 0)), 2);
            if ($categoryId <= 0 || $amount <= 0) {
                continue;
            }
            $description = isset($row['description']) && trim((string) $row['description']) !== ''
                ? trim((string) $row['description'])
                : null;

            $normalized[] = [
                'expense_category_id' => $categoryId,
                'amount' => $amount,
                'description' => $description,
            ];
        }

        return $normalized;
    }

    public function deleteDelivery(Delivery $delivery): void
    {
        DB::transaction(function () use ($delivery): void {
            $delivery->load('orders.items.plant', 'sourcingItems');

            if ($delivery->status !== 'completed' && $delivery->sourcingItems->isNotEmpty()) {
                foreach ($delivery->orders as $order) {
                    foreach ($order->items as $item) {
                        if ((int) $item->delivered_quantity === 0) {
                            $item->update([
                                'cost_price' => $item->plant?->cost_price,
                            ]);
                        }
                    }
                }
            }

            Order::query()
                ->where('delivery_id', $delivery->id)
                ->update(['delivery_id' => null]);

            $delivery->delete();
        });
    }

    /**
     * Build the per-plant & per-source revenue sheet (Own Nursery vs. individual Suppliers) for a delivery trip.
     *
     * @return array{
     *     rows: array<int, array<string, mixed>>,
     *     source_subtotals: array<int, array<string, mixed>>,
     *     totals: array{total_qty: int, total_capital: float, total_sales: float, total_subprofit: float, total_order_discounts: float, total_shipping_fees: float}
     * }
     */
    public function buildTripRevenueSheet(Delivery $delivery): array
    {
        $delivery->loadMissing([
            'orders.items.plant:id,name,price,cost_price',
            'deliveryOrderItems.order.items.plant:id,name,price,cost_price',
            'deliveryOrderItems.plant:id,name,price,cost_price',
            'sourcingItems.supplier:id,name',
        ]);

        $plantMap = [];
        $totalOrderDiscounts = 0.0;
        $totalShippingFees = 0.0;
        $useTripItems = $delivery->status === 'completed' && $delivery->deliveryOrderItems->isNotEmpty();

        if ($useTripItems) {
            foreach ($delivery->deliveryOrderItems->groupBy('order_id') as $tripItems) {
                /** @var Order|null $ord */
                $ord = $tripItems->first()?->order;
                $fullGross = $ord ? (float) $ord->items->sum(
                    fn (OrderItem $i) => (float) ($i->unit_price ?? $i->plant?->price ?? 0) * (int) $i->quantity
                ) : 0.0;
                $orderDiscount = $ord ? (float) ($ord->order_discount ?? 0) : 0.0;
                $orderShip = $ord ? max(0.0, (float) ($ord->shipping_fee ?? 0)) : 0.0;
                $ordTripGross = 0.0;

                foreach ($tripItems as $di) {
                    $qty = (int) $di->quantity;
                    if ($qty <= 0) {
                        continue;
                    }
                    $pid = (int) $di->plant_id;
                    $uPrice = (float) $di->unit_price;
                    $uCost = (float) ($di->cost_price ?? $di->plant?->cost_price ?? 0);
                    $lineGross = $uPrice * $qty;
                    $ordTripGross += $lineGross;
                    $lineDiscount = $fullGross > 0 ? $orderDiscount * ($lineGross / $fullGross) : 0.0;
                    $lineNet = max(0.0, $lineGross - $lineDiscount);
                    $totalOrderDiscounts += min($lineGross, $lineDiscount);

                    if (! isset($plantMap[$pid])) {
                        $plantMap[$pid] = [
                            'plant_id' => $pid,
                            'plant_name' => $di->plant?->name ?? "Plant #{$pid}",
                            'qty' => 0,
                            'order_quantities' => [],
                            'order_slices' => [],
                            'net_revenue' => 0.0,
                            'total_cost' => 0.0,
                            'own_fallback_cost' => (float) ($di->plant?->cost_price ?? $uCost),
                        ];
                    }
                    $plantMap[$pid]['qty'] += $qty;
                    $plantMap[$pid]['order_quantities'][] = $qty;
                    $plantMap[$pid]['order_slices'][] = [
                        'qty' => $qty,
                        'net_revenue' => $lineNet,
                    ];
                    $plantMap[$pid]['net_revenue'] += $lineNet;
                    $plantMap[$pid]['total_cost'] += $uCost * $qty;
                }

                if ($orderShip > 0 && $fullGross > 0) {
                    $totalShippingFees += $orderShip * ($ordTripGross / $fullGross);
                }
            }
        } else {
            foreach ($delivery->orders as $order) {
                $fullGross = (float) $order->items->sum(
                    fn (OrderItem $i) => (float) ($i->unit_price ?? $i->plant?->price ?? 0) * (int) $i->quantity
                );
                $orderDiscount = (float) ($order->order_discount ?? 0);
                $orderShip = max(0.0, (float) ($order->shipping_fee ?? 0));
                $ordTripGross = 0.0;

                foreach ($order->items as $item) {
                    $qty = $delivery->status !== 'completed' && $order->status !== 'delivered'
                        ? max(0, (int) $item->quantity - (int) $item->delivered_quantity)
                        : (int) $item->quantity;
                    if ($qty <= 0) {
                        continue;
                    }
                    $pid = (int) $item->plant_id;
                    $uPrice = (float) ($item->unit_price ?? $item->plant?->price ?? 0);
                    $uCost = (float) ($item->cost_price ?? $item->plant?->cost_price ?? 0);
                    $lineGross = $uPrice * $qty;
                    $ordTripGross += $lineGross;
                    $lineDiscount = $fullGross > 0 ? $orderDiscount * ($lineGross / $fullGross) : 0.0;
                    $lineNet = max(0.0, $lineGross - $lineDiscount);
                    $totalOrderDiscounts += min($lineGross, $lineDiscount);

                    if (! isset($plantMap[$pid])) {
                        $plantMap[$pid] = [
                            'plant_id' => $pid,
                            'plant_name' => $item->plant?->name ?? "Plant #{$pid}",
                            'qty' => 0,
                            'order_quantities' => [],
                            'order_slices' => [],
                            'net_revenue' => 0.0,
                            'total_cost' => 0.0,
                            'own_fallback_cost' => (float) ($item->plant?->cost_price ?? $uCost),
                        ];
                    }
                    $plantMap[$pid]['qty'] += $qty;
                    $plantMap[$pid]['order_quantities'][] = $qty;
                    $plantMap[$pid]['order_slices'][] = [
                        'qty' => $qty,
                        'net_revenue' => $lineNet,
                    ];
                    $plantMap[$pid]['net_revenue'] += $lineNet;
                    $plantMap[$pid]['total_cost'] += $uCost * $qty;
                }

                if ($orderShip > 0 && $fullGross > 0) {
                    $totalShippingFees += $orderShip * ($ordTripGross / $fullGross);
                }
            }
        }

        $sourcingByPlant = [];
        foreach ($delivery->sourcingItems as $src) {
            $sourcingByPlant[(int) $src->plant_id][] = $src;
        }

        $rows = [];
        $sourceMap = [];

        foreach ($plantMap as $pid => $pData) {
            $totalQty = (int) $pData['qty'];
            if ($totalQty <= 0) {
                continue;
            }
            $totalNetRev = round((float) $pData['net_revenue'], 2);
            $totalPlantCost = round((float) $pData['total_cost'], 2);

            $supplierBuckets = [];
            $remainingCap = $totalQty;
            $allocatedSourcedQty = 0;
            $allocatedSourcedCost = 0.0;

            foreach ($sourcingByPlant[$pid] ?? [] as $src) {
                if ($remainingCap <= 0) {
                    break;
                }
                $srcQty = (int) $src->quantity;
                if ($srcQty <= 0) {
                    continue;
                }
                $takeQty = min($srcQty, $remainingCap);
                $ratio = $takeQty / $srcQty;
                $srcCost = round((float) $src->line_total * $ratio, 2);

                $sid = (int) $src->supplier_id;
                $sKey = 'supplier_'.$sid;
                if (! isset($supplierBuckets[$sKey])) {
                    $supplierBuckets[$sKey] = [
                        'source_key' => $sKey,
                        'supplier_id' => $sid,
                        'source_name' => $src->supplier?->name ?? "Supplier #{$sid}",
                        'is_own' => false,
                        'qty' => 0,
                        'total_cost' => 0.0,
                    ];
                }
                $supplierBuckets[$sKey]['qty'] += $takeQty;
                $supplierBuckets[$sKey]['total_cost'] += $srcCost;

                $remainingCap -= $takeQty;
                $allocatedSourcedQty += $takeQty;
                $allocatedSourcedCost += $srcCost;
            }

            $slices = [];
            $ownQty = max(0, $totalQty - $allocatedSourcedQty);
            if ($ownQty > 0) {
                if ($delivery->status === 'completed') {
                    $ownCostTotal = max(0.0, round($totalPlantCost - $allocatedSourcedCost, 2));
                    $ownUnitCost = round($ownCostTotal / $ownQty, 2);
                } else {
                    $ownUnitCost = round((float) $pData['own_fallback_cost'], 2);
                    $ownCostTotal = round($ownQty * $ownUnitCost, 2);
                }
                $slices[] = [
                    'source_key' => 'own',
                    'supplier_id' => null,
                    'source_name' => 'Own Nursery',
                    'is_own' => true,
                    'qty' => $ownQty,
                    'unit_cost' => $ownUnitCost,
                    'total_cost' => $ownCostTotal,
                ];
            }

            foreach ($supplierBuckets as $bucket) {
                $bQty = (int) $bucket['qty'];
                $bCost = round((float) $bucket['total_cost'], 2);
                $slices[] = [
                    'source_key' => $bucket['source_key'],
                    'supplier_id' => $bucket['supplier_id'],
                    'source_name' => $bucket['source_name'],
                    'is_own' => false,
                    'qty' => $bQty,
                    'unit_cost' => $bQty > 0 ? round($bCost / $bQty, 2) : 0.0,
                    'total_cost' => $bCost,
                ];
            }

            $sliceQueue = $pData['order_slices'];
            $allocatedRev = 0.0;
            $sliceCount = count($slices);
            foreach ($slices as $idx => $slice) {
                $isLast = $idx === ($sliceCount - 1);

                $need = (int) $slice['qty'];
                $sliceSubqtys = [];
                $sliceRev = 0.0;
                while ($need > 0 && $sliceQueue !== []) {
                    $headQty = (int) $sliceQueue[0]['qty'];
                    $headRev = (float) $sliceQueue[0]['net_revenue'];
                    $take = min($need, $headQty);
                    $sliceSubqtys[] = $take;
                    $need -= $take;

                    if ($take >= $headQty) {
                        $sliceRev += $headRev;
                        array_shift($sliceQueue);
                    } else {
                        $takenRev = round($headRev * ($take / $headQty), 2);
                        $sliceRev += $takenRev;
                        $sliceQueue[0]['qty'] = $headQty - $take;
                        $sliceQueue[0]['net_revenue'] = $headRev - $takenRev;
                    }
                }
                if ($need > 0) {
                    $sliceSubqtys[] = $need;
                }

                $rev = $isLast
                    ? round($totalNetRev - $allocatedRev, 2)
                    : round($sliceRev, 2);
                $allocatedRev += $rev;

                $cost = round((float) $slice['total_cost'], 2);
                $subProfit = round($rev - $cost, 2);
                $avgUnitPrice = $slice['qty'] > 0 ? round($rev / $slice['qty'], 2) : 0.0;
                $marginPct = $rev > 0 ? round(($subProfit / $rev) * 100, 1) : 0.0;

                $row = [
                    'plant_id' => $pid,
                    'plant_name' => $pData['plant_name'],
                    'source_key' => $slice['source_key'],
                    'supplier_id' => $slice['supplier_id'],
                    'source_name' => $slice['source_name'],
                    'is_own' => $slice['is_own'],
                    'subquantities' => $sliceSubqtys,
                    'subquantity_label' => implode(' + ', $sliceSubqtys),
                    'qty' => $slice['qty'],
                    'avg_unit_price' => $avgUnitPrice,
                    'revenue' => $rev,
                    'unit_cost' => $slice['unit_cost'],
                    'total_cost' => $cost,
                    'sub_profit' => $subProfit,
                    'margin_pct' => $marginPct,
                ];
                $rows[] = $row;

                $sKey = $slice['source_key'];
                if (! isset($sourceMap[$sKey])) {
                    $sourceMap[$sKey] = [
                        'source_key' => $sKey,
                        'supplier_id' => $slice['supplier_id'],
                        'source_name' => $slice['source_name'],
                        'is_own' => $slice['is_own'],
                        'qty' => 0,
                        'revenue' => 0.0,
                        'cost' => 0.0,
                        'sub_profit' => 0.0,
                    ];
                }
                $sourceMap[$sKey]['qty'] += $slice['qty'];
                $sourceMap[$sKey]['revenue'] += $rev;
                $sourceMap[$sKey]['cost'] += $cost;
                $sourceMap[$sKey]['sub_profit'] += $subProfit;
            }
        }

        usort($rows, function (array $a, array $b): int {
            $pCmp = strnatcasecmp($a['plant_name'], $b['plant_name']);
            if ($pCmp !== 0) {
                return $pCmp;
            }
            $ownCmp = ($b['is_own'] ? 1 : 0) <=> ($a['is_own'] ? 1 : 0);
            if ($ownCmp !== 0) {
                return $ownCmp;
            }

            return strnatcasecmp($a['source_name'], $b['source_name']);
        });

        $grandRevenue = round((float) array_sum(array_column($rows, 'revenue')), 2);
        $sourceSubtotals = array_map(function (array $src) use ($grandRevenue): array {
            $rev = round($src['revenue'], 2);
            $cost = round($src['cost'], 2);
            $subProfit = round($rev - $cost, 2);

            return [
                'source_key' => $src['source_key'],
                'supplier_id' => $src['supplier_id'],
                'source_name' => $src['source_name'],
                'is_own' => $src['is_own'],
                'qty' => (int) $src['qty'],
                'revenue' => $rev,
                'cost' => $cost,
                'sub_profit' => $subProfit,
                'margin_pct' => $rev > 0 ? round(($subProfit / $rev) * 100, 1) : 0.0,
                'revenue_share_pct' => $grandRevenue > 0 ? round(($rev / $grandRevenue) * 100, 1) : 0.0,
            ];
        }, array_values($sourceMap));

        usort($sourceSubtotals, function (array $a, array $b): int {
            $ownCmp = ($b['is_own'] ? 1 : 0) <=> ($a['is_own'] ? 1 : 0);
            if ($ownCmp !== 0) {
                return $ownCmp;
            }

            return $b['revenue'] <=> $a['revenue'];
        });

        $totals = [
            'total_qty' => (int) array_sum(array_column($rows, 'qty')),
            'total_capital' => round((float) array_sum(array_column($rows, 'total_cost')), 2),
            'total_sales' => $grandRevenue,
            'total_subprofit' => round((float) array_sum(array_column($rows, 'sub_profit')), 2),
            'total_order_discounts' => round($totalOrderDiscounts, 2),
            'total_shipping_fees' => round($totalShippingFees, 2),
        ];

        return [
            'rows' => $rows,
            'source_subtotals' => $sourceSubtotals,
            'totals' => $totals,
        ];
    }

    private function syncSourcing(Delivery $delivery, array $sourcingRows): void
    {
        $delivery->load(['orders.items.plant', 'deliveryOrderItems']);

        $neededByPlant = [];
        if ($delivery->status === 'completed' && $delivery->deliveryOrderItems->isNotEmpty()) {
            foreach ($delivery->deliveryOrderItems as $di) {
                $pid = (int) $di->plant_id;
                $neededByPlant[$pid] = ($neededByPlant[$pid] ?? 0) + (int) $di->quantity;
            }
        } else {
            foreach ($delivery->orders as $order) {
                foreach ($order->items as $item) {
                    $pid = (int) $item->plant_id;
                    $qty = $order->status === 'delivered'
                        ? (int) $item->quantity
                        : max(0, (int) $item->quantity - (int) $item->delivered_quantity);
                    $neededByPlant[$pid] = ($neededByPlant[$pid] ?? 0) + $qty;
                }
            }
        }

        $delivery->sourcingItems()->delete();

        $sourcedByPlant = [];
        foreach ($sourcingRows as $row) {
            $plantId = (int) ($row['plant_id'] ?? 0);
            $supplierId = (int) ($row['supplier_id'] ?? 0);
            $qty = (int) ($row['quantity'] ?? 0);
            $unitCost = round((float) ($row['unit_cost'] ?? 0), 2);
            $notes = isset($row['notes']) && trim((string) $row['notes']) !== ''
                ? trim((string) $row['notes'])
                : null;

            if ($qty <= 0 || $plantId <= 0 || $supplierId <= 0) {
                continue;
            }

            $sourcedByPlant[$plantId] = ($sourcedByPlant[$plantId] ?? 0) + $qty;
            $maxNeeded = $neededByPlant[$plantId] ?? 0;
            if ($maxNeeded <= 0 || $sourcedByPlant[$plantId] > $maxNeeded) {
                throw ValidationException::withMessages([
                    'sourcing' => 'Total sourced quantity across suppliers cannot exceed the plant quantity needed for this delivery.',
                ]);
            }

            DeliverySourcingItem::create([
                'delivery_id' => $delivery->id,
                'plant_id' => $plantId,
                'supplier_id' => $supplierId,
                'quantity' => $qty,
                'unit_cost' => $unitCost,
                'line_total' => round($qty * $unitCost, 2),
                'notes' => $notes,
            ]);
        }

        $this->applyBlendedCostsToDelivery($delivery);
    }

    private function applyBlendedCostsToDelivery(Delivery $delivery): void
    {
        $delivery->load(['orders.items.plant', 'sourcingItems']);

        $neededByPlant = [];
        $plantsById = [];
        foreach ($delivery->orders as $order) {
            foreach ($order->items as $item) {
                $pid = (int) $item->plant_id;
                $qty = $order->status === 'delivered'
                    ? (int) $item->quantity
                    : max(0, (int) $item->quantity - (int) $item->delivered_quantity);
                $neededByPlant[$pid] = ($neededByPlant[$pid] ?? 0) + $qty;
                if ($item->plant) {
                    $plantsById[$pid] = $item->plant;
                }
            }
        }

        $sourcedQtyByPlant = [];
        $sourcedCostByPlant = [];
        foreach ($delivery->sourcingItems as $src) {
            $pid = (int) $src->plant_id;
            $sourcedQtyByPlant[$pid] = ($sourcedQtyByPlant[$pid] ?? 0) + (int) $src->quantity;
            $sourcedCostByPlant[$pid] = ($sourcedCostByPlant[$pid] ?? 0.0) + (float) $src->line_total;
        }

        $blendedCostByPlant = [];
        foreach ($neededByPlant as $pid => $totalNeeded) {
            $plant = $plantsById[$pid] ?? Plant::find($pid);
            $ownCost = (float) ($plant?->cost_price ?? 0.0);
            $sourcedQty = min($totalNeeded, (int) ($sourcedQtyByPlant[$pid] ?? 0));
            $sourcedCost = (float) ($sourcedCostByPlant[$pid] ?? 0.0);
            $ownQty = max(0, $totalNeeded - $sourcedQty);

            $blendedCostByPlant[$pid] = $totalNeeded > 0
                ? round((($ownQty * $ownCost) + $sourcedCost) / $totalNeeded, 2)
                : $ownCost;
        }

        foreach ($delivery->orders as $order) {
            foreach ($order->items as $item) {
                $pid = (int) $item->plant_id;
                if ((int) $item->delivered_quantity === 0 && array_key_exists($pid, $blendedCostByPlant)) {
                    $item->update(['cost_price' => $blendedCostByPlant[$pid]]);
                }
            }
        }
    }

    /**
     * @param  array<int|string, mixed>|null  $deliveredItems
     * @return array<int, int>
     */
    private function normalizeDeliveredItemsMap(?array $deliveredItems): array
    {
        if (! is_array($deliveredItems)) {
            return [];
        }

        $map = [];
        foreach ($deliveredItems as $key => $val) {
            if (is_array($val) && array_key_exists('order_item_id', $val)) {
                $map[(int) $val['order_item_id']] = max(0, (int) ($val['quantity'] ?? 0));
            } else {
                $map[(int) $key] = max(0, (int) $val);
            }
        }

        return $map;
    }

    private function finalizeAndCompleteDelivery(Delivery $delivery, array $deliveredMap = [], bool $skipStockDeduction = false): void
    {
        $delivery->refresh()->load(['orders.items.plant', 'orders.personnel', 'orders.secondaryPersonnel', 'sourcingItems']);

        $sourcedQtyByPlant = [];
        $sourcedCostByPlant = [];
        foreach ($delivery->sourcingItems as $src) {
            $pid = (int) $src->plant_id;
            $sourcedQtyByPlant[$pid] = ($sourcedQtyByPlant[$pid] ?? 0) + (int) $src->quantity;
            $sourcedCostByPlant[$pid] = ($sourcedCostByPlant[$pid] ?? 0.0) + (float) $src->line_total;
        }

        $activeOrders = [];
        $qtyThisTripByItem = [];
        $isHistoricalOrder = [];
        $totalThisTripByPlant = [];
        $unfulfilledQtyByPlant = [];
        $freshDeliveryNeedByPlant = [];
        $unfulfilledItemsByPlant = [];
        $historicalItemsByPlant = [];

        foreach ($delivery->orders as $order) {
            $wasAlreadyDelivered = $order->status === 'delivered' && (bool) $order->stock_deducted;
            $isPreviouslyDelivered = $order->status === 'delivered';
            $orderTripTotalQty = 0;

            foreach ($order->items as $item) {
                $orderedQty = (int) $item->quantity;
                $alreadyDelivered = $wasAlreadyDelivered ? $orderedQty : min($orderedQty, (int) $item->delivered_quantity);
                $remaining = max(0, $orderedQty - $alreadyDelivered);

                if ($wasAlreadyDelivered && $remaining === 0 && $orderedQty > 0 && ! array_key_exists($item->id, $deliveredMap)) {
                    $qtyThisTrip = $orderedQty;
                    $isHistorical = true;
                } else {
                    $qtyThisTrip = array_key_exists($item->id, $deliveredMap)
                        ? max(0, min($remaining, (int) $deliveredMap[$item->id]))
                        : $remaining;
                    $isHistorical = false;
                }

                $qtyThisTripByItem[$item->id] = $qtyThisTrip;
                $orderTripTotalQty += $qtyThisTrip;

                if ($qtyThisTrip > 0) {
                    $pid = (int) $item->plant_id;
                    $totalThisTripByPlant[$pid] = ($totalThisTripByPlant[$pid] ?? 0) + $qtyThisTrip;
                    if (! $isHistorical) {
                        $unfulfilledQtyByPlant[$pid] = ($unfulfilledQtyByPlant[$pid] ?? 0) + $qtyThisTrip;
                        $unfulfilledItemsByPlant[$pid][] = $item;
                        if (! $isPreviouslyDelivered) {
                            $freshDeliveryNeedByPlant[$pid] = ($freshDeliveryNeedByPlant[$pid] ?? 0) + $qtyThisTrip;
                        }
                    } else {
                        $historicalItemsByPlant[$pid][] = $item;
                    }
                }
            }

            if ($orderTripTotalQty === 0) {
                // Entire order left behind — return it to planner without touching stock or status
                $order->update(['delivery_id' => null]);
                continue;
            }

            $activeOrders[] = $order;
            $isHistoricalOrder[$order->id] = $wasAlreadyDelivered;
        }

        if ($activeOrders === []) {
            return;
        }

        // Block completion if any plant being newly delivered exceeds available own stock + external supplier sourcing
        if (! $skipStockDeduction && $freshDeliveryNeedByPlant !== []) {
            $this->orderService->assertStockResolvedForPlants(
                $freshDeliveryNeedByPlant,
                $sourcedQtyByPlant,
                'Assign external supplier(s), restock first, or reduce the delivered quantity for undelivered plants.'
            );
        }

        // Consume FIFO & allocate blended external supplier costs strictly for units delivered on this trip
        $tripItemCostById = [];
        foreach ($totalThisTripByPlant as $pid => $totalThisTrip) {
            $plant = Plant::find($pid);
            $fallbackCost = (float) ($plant?->cost_price ?? 0.0);
            $totalUnfulfilled = $unfulfilledQtyByPlant[$pid] ?? 0;

            $sourcedQty = min($totalThisTrip, (int) ($sourcedQtyByPlant[$pid] ?? 0));
            $sourcedCostTotal = (float) ($sourcedCostByPlant[$pid] ?? 0.0);

            if ($totalUnfulfilled > 0) {
                $ownQtyNeeded = max(0, $totalUnfulfilled - min($totalUnfulfilled, $sourcedQty));
                $fifo = (! $skipStockDeduction && $plant && $ownQtyNeeded > 0)
                    ? $this->stockLots->consumeFifo($plant, $ownQtyNeeded)
                    : ['deducted_qty' => 0, 'total_cost' => 0.0, 'allocations' => []];

                $unfulfilledOwn = max(0, $ownQtyNeeded - $fifo['deducted_qty']);
                $ownCostTotal = $fifo['total_cost'] + ($unfulfilledOwn * $fallbackCost);

                $alreadyDeductedOwnQty = max(0, $totalThisTrip - $totalUnfulfilled);
                $combinedCostTotal = $ownCostTotal + ($alreadyDeductedOwnQty * $fallbackCost) + $sourcedCostTotal;
                $blendedCost = $totalThisTrip > 0 ? round($combinedCostTotal / $totalThisTrip, 2) : $fallbackCost;

                $allocQueue = $fifo['allocations'];
                $allocIdx = 0;

                foreach ($unfulfilledItemsByPlant[$pid] ?? [] as $orderItem) {
                    $qtyForTrip = (int) ($qtyThisTripByItem[$orderItem->id] ?? 0);
                    $needForItem = $qtyForTrip;
                    $assignedQty = 0;

                    while ($needForItem > 0 && $allocIdx < count($allocQueue)) {
                        $take = min($needForItem, (int) $allocQueue[$allocIdx]['quantity']);
                        if ($take > 0) {
                            OrderItemLotAllocation::create([
                                'order_item_id' => $orderItem->id,
                                'stock_lot_id' => $allocQueue[$allocIdx]['stock_lot_id'],
                                'supplier_id' => $allocQueue[$allocIdx]['supplier_id'],
                                'source_label' => $allocQueue[$allocIdx]['source_label'],
                                'quantity' => $take,
                                'unit_cost' => $allocQueue[$allocIdx]['unit_cost'],
                            ]);
                            $allocQueue[$allocIdx]['quantity'] -= $take;
                            $needForItem -= $take;
                            $assignedQty += $take;
                        }
                        if ($allocQueue[$allocIdx]['quantity'] <= 0) {
                            $allocIdx++;
                        }
                    }

                    $prevDelivered = (int) $orderItem->delivered_quantity;
                    $prevCostTotal = $prevDelivered * (float) ($orderItem->cost_price ?? $fallbackCost);
                    $newTotalDelivered = $prevDelivered + $qtyForTrip;
                    $cumulativeCost = $newTotalDelivered > 0
                        ? round(($prevCostTotal + ($qtyForTrip * $blendedCost)) / $newTotalDelivered, 2)
                        : $blendedCost;

                    $nextStockDeductedQty = ($skipStockDeduction && $prevDelivered === 0)
                        ? 0
                        : (int) ($orderItem->stock_deducted_qty ?? 0) + $assignedQty;

                    $orderItem->update([
                        'delivered_quantity' => $newTotalDelivered,
                        'stock_deducted_qty' => $nextStockDeductedQty,
                        'cost_price' => $cumulativeCost,
                    ]);

                    $tripItemCostById[$orderItem->id] = $blendedCost;
                }
            } else {
                $ownQty = max(0, $totalThisTrip - $sourcedQty);
                $blendedCost = $totalThisTrip > 0
                    ? round((($ownQty * $fallbackCost) + $sourcedCostTotal) / $totalThisTrip, 2)
                    : $fallbackCost;
            }

            foreach ($historicalItemsByPlant[$pid] ?? [] as $orderItem) {
                $orderItem->update([
                    'delivered_quantity' => (int) $orderItem->quantity,
                    'cost_price' => $blendedCost,
                ]);
                $tripItemCostById[$orderItem->id] = $blendedCost;
            }
        }

        // Record exact per-trip line items + settle cumulative order commissions strictly from delivered order profit
        $hasSourcing = $delivery->sourcingItems->isNotEmpty();

        foreach ($activeOrders as $order) {
            $order->refresh()->load('items.plant', 'personnel', 'secondaryPersonnel');

            foreach ($order->items as $item) {
                $qTrip = (int) ($qtyThisTripByItem[$item->id] ?? 0);
                if ($qTrip <= 0) {
                    continue;
                }
                $uPrice = (float) ($item->unit_price ?? $item->plant?->price ?? 0);
                $uCost = (float) ($tripItemCostById[$item->id] ?? $item->cost_price ?? $item->plant?->cost_price ?? 0);

                DeliveryOrderItem::create([
                    'delivery_id' => $delivery->id,
                    'order_id' => $order->id,
                    'order_item_id' => $item->id,
                    'plant_id' => $item->plant_id,
                    'quantity' => $qTrip,
                    'unit_price' => $uPrice,
                    'cost_price' => $uCost,
                ]);
            }

            $rawOrderedAt = trim((string) $order->ordered_at);
            $orderedAt = ($rawOrderedAt === '' || strtoupper($rawOrderedAt) === 'N/A')
                ? $delivery->delivery_date
                : $order->ordered_at;

            $commissionRate = $this->orderService->resolveOrderCommissionRate($order, false);
            $secondaryCommissionRate = $this->orderService->resolveOrderCommissionRate($order, true);

            $wasHistorical = $isHistoricalOrder[$order->id] ?? false;
            $hasExistingCommission = (float) ($order->commission_amount ?? 0) > 0;
            $hasExistingSecondaryCommission = (float) ($order->secondary_commission_amount ?? 0) > 0;

            $realized = $this->orderService->computeRealizedProfitMetrics($order, true);

            if (($wasHistorical || ($order->status === 'delivered' && $order->personnel_id === null)) && ! $hasSourcing && $hasExistingCommission) {
                $commissionAmount = (float) $order->commission_amount;
            } else {
                $commissionAmount = $this->orderService->computeCommissionAmount(
                    'delivered',
                    $order->personnel_id,
                    $realized['net_total'],
                    $realized['total_cost'],
                    $commissionRate,
                    null,
                );
            }

            if ($wasHistorical && ! $hasSourcing && $hasExistingSecondaryCommission) {
                $secondaryCommissionAmount = (float) $order->secondary_commission_amount;
            } else {
                $secondaryCommissionAmount = $this->orderService->computeCommissionAmount(
                    'delivered',
                    $order->secondary_personnel_id,
                    $realized['net_total'],
                    $realized['total_cost'],
                    $secondaryCommissionRate,
                    null,
                );
            }

            $allFulfilled = $order->items->every(
                fn (OrderItem $i) => (int) $i->delivered_quantity >= (int) $i->quantity
            );

            $order->update([
                'delivery_id' => $allFulfilled ? $delivery->id : null,
                'ordered_at' => $orderedAt,
                'delivered_at' => $allFulfilled ? $delivery->delivery_date : $order->delivered_at,
                'status' => $allFulfilled ? 'delivered' : 'partially_delivered',
                'stock_deducted' => true,
                'commission_amount' => $commissionAmount,
                'secondary_commission_amount' => $secondaryCommissionAmount,
            ]);
        }
    }

    /**
     * Summarize a completed trip's portion of an order from DeliveryOrderItem records.
     *
     * @param  \Illuminate\Support\Collection<int, DeliveryOrderItem>  $tripItems
     * @return array<string, mixed>
     */
    private function summarizeDeliveryOrder(Order $order, $tripItems, Delivery $delivery): array
    {
        $fullGross = (float) $order->items->sum(
            fn (OrderItem $i) => (float) ($i->unit_price ?? $i->plant?->price ?? 0) * (int) $i->quantity
        );
        $tripGross = 0.0;
        $tripCost = 0.0;
        $tripQty = 0;

        $mappedItems = $tripItems->map(function (DeliveryOrderItem $di) use (&$tripGross, &$tripCost, &$tripQty): array {
            $qty = (int) $di->quantity;
            $uPrice = (float) $di->unit_price;
            $uCost = (float) ($di->cost_price ?? $di->plant?->cost_price ?? 0);
            $tripGross += $uPrice * $qty;
            $tripCost += $uCost * $qty;
            $tripQty += $qty;

            return [
                'id' => $di->order_item_id,
                'plant_id' => $di->plant_id,
                'plant_name' => $di->plant?->name ?? 'Unknown Plant',
                'plant_size' => $di->plant?->size,
                'quantity' => $qty,
                'ordered_quantity' => (int) ($di->orderItem?->quantity ?? $qty),
                'delivered_quantity' => (int) ($di->orderItem?->delivered_quantity ?? $qty),
                'remaining_quantity' => $qty,
                'stock_quantity' => (int) ($di->plant?->stock_quantity ?? 0),
                'unit_price' => $uPrice,
                'cost_price' => $uCost,
                'own_cost_price' => (float) ($di->plant?->cost_price ?? 0),
                'item_discount' => round((float) ($di->orderItem?->item_discount ?? 0), 2),
                'is_freebie' => (bool) ($di->orderItem?->is_freebie ?? false),
                'line_total' => round($uPrice * $qty, 2),
            ];
        })->values()->all();

        $discount = (float) ($order->order_discount ?? 0);
        $tripDiscount = $fullGross > 0 ? $discount * ($tripGross / $fullGross) : 0.0;
        $shipping = max(0.0, (float) ($order->shipping_fee ?? 0));
        $tripShipping = $fullGross > 0 ? $shipping * ($tripGross / $fullGross) : 0.0;
        $tripNet = max(0.0, $tripGross - $tripDiscount) + $tripShipping;

        $fullOrderSummary = $this->summarizeOrder($order, false);
        $fullQty = (int) $order->items->sum('quantity');

        $location = $this->resolveLocation($order->customer?->address);

        return [
            'id' => $order->id,
            'customer_id' => $order->customer_id,
            'customer_name' => $order->customer?->displayName() ?? 'Unknown Customer',
            'customer_real_name' => $order->customer?->secondaryName(),
            'customer_fb_name' => $order->customer?->fb_name,
            'customer_contact' => $order->customer?->contact_no,
            'customer_address' => $order->customer?->address,
            'customer_landmark' => $order->customer?->landmark,
            'area' => $location['area'],
            'municipality' => $location['municipality'],
            'is_na_address' => $location['is_na'],
            'personnel_id' => $order->personnel_id,
            'personnel_name' => $order->personnel ? trim($order->personnel->first_name.' '.$order->personnel->last_name) : null,
            'secondary_personnel_id' => $order->secondary_personnel_id,
            'secondary_personnel_name' => $order->secondaryPersonnel
                ? trim($order->secondaryPersonnel->first_name.' '.$order->secondaryPersonnel->last_name)
                : null,
            'personnel_role' => $order->personnel?->role,
            'personnel_default_rate' => $order->personnel ? (float) $order->personnel->default_commission_rate : null,
            'ordered_at' => $order->ordered_at,
            'status' => $order->status,
            'price_type' => $order->price_type,
            'order_discount' => round($tripDiscount, 2),
            'shipping_fee' => round($tripShipping, 2),
            'gross_total' => round($tripGross, 2),
            'net_total' => round($tripNet, 2),
            'total_cost' => round($tripCost, 2),
            'net_profit' => round($tripNet - $tripCost, 2),
            'total_qty' => $fullQty,
            'delivered_qty' => (int) $order->items->sum('delivered_quantity'),
            'remaining_qty' => max(0, $fullQty - (int) $order->items->sum('delivered_quantity')),
            'trip_qty' => $tripQty,
            'items' => $mappedItems,
            'full_order' => $fullOrderSummary,
        ];
    }

    /**
     * Build a compact summary array for planner cards and batch detail lists.
     *
     * @return array<string, mixed>
     */
    private function summarizeOrder(Order $order, bool $useRemainingForTotals = false): array
    {
        $fullGross = (float) $order->items->sum(
            fn (OrderItem $item) => (float) ($item->unit_price ?? $item->plant?->price ?? 0) * (int) $item->quantity
        );
        $gross = (float) $order->items->sum(function (OrderItem $item) use ($useRemainingForTotals, $order): float {
            $qty = $useRemainingForTotals && $order->status !== 'delivered'
                ? max(0, (int) $item->quantity - (int) $item->delivered_quantity)
                : (int) $item->quantity;

            return (float) ($item->unit_price ?? $item->plant?->price ?? 0) * $qty;
        });
        $cost = (float) $order->items->sum(function (OrderItem $item) use ($useRemainingForTotals, $order): float {
            $qty = $useRemainingForTotals && $order->status !== 'delivered'
                ? max(0, (int) $item->quantity - (int) $item->delivered_quantity)
                : (int) $item->quantity;

            return (float) ($item->cost_price ?? $item->plant?->cost_price ?? 0) * $qty;
        });
        $fullDiscount = (float) ($order->order_discount ?? 0);
        $discount = $useRemainingForTotals && $order->status !== 'delivered' && $fullGross > 0
            ? $fullDiscount * ($gross / $fullGross)
            : $fullDiscount;
        $fullShipping = max(0.0, (float) ($order->shipping_fee ?? 0));
        $shipping = $useRemainingForTotals && $order->status !== 'delivered' && $fullGross > 0
            ? $fullShipping * ($gross / $fullGross)
            : $fullShipping;
        $commission = (float) ($order->commission_amount ?? 0);
        $secondaryCommission = (float) ($order->secondary_commission_amount ?? 0);
        $totalCommission = round($commission + $secondaryCommission, 2);
        $netTotal = max(0.0, $gross - $discount) + $shipping;
        $location = $this->resolveLocation($order->customer?->address);

        $totalQty = (int) $order->items->sum('quantity');
        $deliveredQty = $order->status === 'delivered'
            ? $totalQty
            : ($order->status === 'partially_delivered' ? (int) $order->items->sum('delivered_quantity') : 0);

        return [
            'id' => $order->id,
            'customer_id' => $order->customer_id,
            'customer_name' => $order->customer?->displayName() ?? 'Unknown Customer',
            'customer_real_name' => $order->customer?->secondaryName(),
            'customer_fb_name' => $order->customer?->fb_name,
            'customer_contact' => $order->customer?->contact_no,
            'customer_address' => $order->customer?->address,
            'customer_landmark' => $order->customer?->landmark,
            'area' => $location['area'],
            'municipality' => $location['municipality'],
            'is_na_address' => $location['is_na'],
            'personnel_id' => $order->personnel_id,
            'personnel_name' => $order->personnel ? trim($order->personnel->first_name.' '.$order->personnel->last_name) : null,
            'secondary_personnel_id' => $order->secondary_personnel_id,
            'secondary_personnel_name' => $order->secondaryPersonnel
                ? trim($order->secondaryPersonnel->first_name.' '.$order->secondaryPersonnel->last_name)
                : null,
            'personnel_role' => $order->personnel?->role,
            'personnel_default_rate' => $order->personnel ? (float) $order->personnel->default_commission_rate : null,
            'ordered_at' => $order->ordered_at,
            'status' => $order->status,
            'price_type' => $order->price_type,
            'order_discount' => round($discount, 2),
            'shipping_fee' => round($shipping, 2),
            'commission_rate' => (float) ($order->commission_rate ?? 0.10),
            'commission_amount' => round($commission, 2),
            'secondary_commission_rate' => (float) ($order->secondary_commission_rate ?? 0.0),
            'secondary_commission_amount' => round($secondaryCommission, 2),
            'total_commission_amount' => $totalCommission,
            'gross_total' => round($gross, 2),
            'net_total' => round($netTotal, 2),
            'total_cost' => round($cost, 2),
            'net_profit' => round($netTotal - $cost - ($useRemainingForTotals ? 0.0 : $totalCommission), 2),
            'total_qty' => $totalQty,
            'delivered_qty' => $deliveredQty,
            'remaining_qty' => max(0, $totalQty - $deliveredQty),
            'items' => $order->items->map(function (OrderItem $item) use ($order): array {
                $qty = (int) $item->quantity;
                $deliv = $order->status === 'delivered'
                    ? $qty
                    : ($order->status === 'partially_delivered' ? min($qty, (int) $item->delivered_quantity) : 0);
                $rem = max(0, $qty - $deliv);
                $uPrice = (float) ($item->unit_price ?? $item->plant?->price ?? 0);

                return [
                    'id' => $item->id,
                    'plant_id' => $item->plant_id,
                    'plant_name' => $item->plant?->name ?? 'Unknown Plant',
                    'plant_size' => $item->plant?->size,
                    'quantity' => $qty,
                    'delivered_quantity' => $deliv,
                    'remaining_quantity' => $rem,
                    'stock_quantity' => (int) ($item->plant?->stock_quantity ?? 0),
                    'unit_price' => $uPrice,
                    'cost_price' => (float) ($item->cost_price ?? $item->plant?->cost_price ?? 0),
                    'own_cost_price' => (float) ($item->plant?->cost_price ?? 0),
                    'item_discount' => round((float) ($item->item_discount ?? 0), 2),
                    'is_freebie' => (bool) $item->is_freebie,
                    'line_total' => round($uPrice * $qty, 2),
                ];
            })->values()->all(),
        ];
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<int, string> */
    private const TO_SEEDLINGS = [
        'Atis',
        'Guapple',
        'Kasoy',
        'Kasoy XL',
        'Marang',
        'Sampalok',
        'American Lemon',
        'Caimito',
        'Star Apple',
        'Longgan',
        'Lychee',
        'Magic Fruit',
        'Magic Fruit XL',
        'Pomegranate',
        'Pomegranate (XL)',
        'Native Coconut',
        'Saba',
        'Lakatan',
        'Latundan',
        'Chico S',
    ];

    /** @var array<int, string> */
    private const TO_ROOTED = [
        'Siniguelas',
        'Cinammon Laurel',
        'Rooted Dragon Fruit',
        'Madre de Agua Rooted',
        'Rooted Mulberry',
    ];

    /** @var array<int, string> */
    private const TO_BUDDED = [
        'Kiat-kiat',
        'Kiat-kiat XL',
    ];

    /** @var array<int, string> */
    private const TO_GRAFTED = [
        'Latexless Langka',
    ];

    /** @var array<int, array{from: string, to: string, unit_cost: float}> */
    private const XL_STOCK_MOVES = [
        ['from' => 'Kasoy', 'to' => 'Kasoy XL', 'unit_cost' => 90.00],
        ['from' => 'Macopa', 'to' => 'Macopa XL', 'unit_cost' => 80.00],
        ['from' => 'Kiat-kiat', 'to' => 'Kiat-kiat XL', 'unit_cost' => 80.00],
        ['from' => 'Bangkok Santol', 'to' => 'Bangkok Santol XL', 'unit_cost' => 105.00],
    ];

    /** @var array<int, string> */
    private const SMALL_PLANTS = [
        'Calamansi Small',
        'Guimaras Mango Small',
        'Avocado S',
        'Chico S',
        'Lanzones S',
        'Rambutan S',
        'Mangosteen',
        'Guyabano',
        'Langka',
    ];

    /** @var array<int, string> */
    private const LARGE_PLANTS = [
        'Calamansi L Fruiting',
    ];

    /** @var array<int, string> */
    private const XL_PLANTS = [
        'African Talisay XL',
        'Avocado Seedless XL',
        'Bangkok Santol XL',
        'Calamansi XL Fruiting',
        'Chico XL',
        'Giant Duhat XL',
        'Grafted Pili XL',
        'Guimaras Mango XL',
        'Kasoy XL',
        'Kiat-kiat XL',
        'Macopa XL',
        'Magic Fruit XL',
        'Pine Tree (XL, 4 ft)',
        'Pomegranate (XL)',
        'Rambutan XL',
        'Siniguelas',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('plants') || ! Schema::hasColumn('plants', 'size') || ! DB::table('plants')->exists()) {
            return;
        }

        DB::transaction(function (): void {
            $now = now()->toDateTimeString();

            $norm = static fn (?string $value): string => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $value)) ?? '');

            $findClassificationId = static function (string $name) use ($norm): ?int {
                $target = $norm($name);
                foreach (DB::table('classifications')->select(['id', 'name'])->get() as $row) {
                    if ($norm($row->name) === $target) {
                        return (int) $row->id;
                    }
                }

                return null;
            };

            $ensureClassificationId = static function (string $name) use ($findClassificationId, $now): int {
                $existing = $findClassificationId($name);
                if ($existing !== null) {
                    return $existing;
                }

                return (int) DB::table('classifications')->insertGetId([
                    'name' => $name,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            };

            // 1. Classifications & moves
            $seedlingsId = $ensureClassificationId('Seedlings');
            $graftedId = $ensureClassificationId('Grafted');
            $forestTreesId = $ensureClassificationId('Forest Trees');
            $ensureClassificationId('Cuttings');
            $rootedId = $ensureClassificationId('Rooted');

            $buddedCalamansiId = $findClassificationId('Budded Calamansi');
            $buddedId = $findClassificationId('Budded');
            if ($buddedCalamansiId !== null && $buddedId === null) {
                DB::table('classifications')
                    ->where('id', $buddedCalamansiId)
                    ->update(['name' => 'Budded', 'updated_at' => $now]);
                $buddedId = $buddedCalamansiId;
            } elseif ($buddedCalamansiId !== null && $buddedId !== null) {
                DB::table('plants')
                    ->where('classification_id', $buddedCalamansiId)
                    ->update(['classification_id' => $buddedId, 'updated_at' => $now]);
                DB::table('classifications')->where('id', $buddedCalamansiId)->delete();
            } else {
                $buddedId = $ensureClassificationId('Budded');
            }

            $movePlantsByName = static function (array $names, int $targetClassificationId) use ($norm, $now): void {
                $targets = array_flip(array_map($norm, $names));
                $ids = [];
                foreach (DB::table('plants')->select(['id', 'name', 'classification_id'])->get() as $plant) {
                    if (isset($targets[$norm($plant->name)]) && (int) $plant->classification_id !== $targetClassificationId) {
                        $ids[] = (int) $plant->id;
                    }
                }
                if ($ids !== []) {
                    DB::table('plants')
                        ->whereIn('id', $ids)
                        ->update(['classification_id' => $targetClassificationId, 'updated_at' => $now]);
                }
            };

            $movePlantsByName(self::TO_SEEDLINGS, $seedlingsId);

            $seedGrownId = $findClassificationId('Seed-grown');
            if ($seedGrownId !== null) {
                DB::table('plants')
                    ->where('classification_id', $seedGrownId)
                    ->update(['classification_id' => $seedlingsId, 'updated_at' => $now]);
                if (DB::table('plants')->where('classification_id', $seedGrownId)->count() === 0) {
                    DB::table('classifications')->where('id', $seedGrownId)->delete();
                }
            }

            $movePlantsByName(self::TO_ROOTED, $rootedId);
            $movePlantsByName(self::TO_BUDDED, $buddedId);
            $movePlantsByName(self::TO_GRAFTED, $graftedId);

            $treesId = $findClassificationId('Trees');
            if ($treesId !== null) {
                DB::table('plants')
                    ->where('classification_id', $treesId)
                    ->update(['classification_id' => $forestTreesId, 'updated_at' => $now]);
                if (DB::table('plants')->where('classification_id', $treesId)->count() === 0) {
                    DB::table('classifications')->where('id', $treesId)->delete();
                }
            }

            // 2. Ensure new Michael catalog plants exist at 0 stock
            $findPlant = static function (string $name) use ($norm): ?object {
                $target = $norm($name);
                foreach (DB::table('plants')->orderBy('id')->get() as $plant) {
                    if ($norm($plant->name) === $target) {
                        return $plant;
                    }
                }

                return null;
            };

            if ($findPlant('Avocado Lagkitan') === null) {
                DB::table('plants')->insert([
                    'classification_id' => $graftedId,
                    'name' => 'Avocado Lagkitan',
                    'size' => 'Medium',
                    'price' => 250.00,
                    'pickup_price' => 180.00,
                    'discounted_price' => null,
                    'cost_price' => 120.00,
                    'stock_quantity' => 0,
                    'last_restocked_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $rambutanXl = $findPlant('Rambutan XL');
            if ($rambutanXl === null) {
                $rambutanXlId = (int) DB::table('plants')->insertGetId([
                    'classification_id' => $graftedId,
                    'name' => 'Rambutan XL',
                    'size' => 'XL',
                    'price' => 300.00,
                    'pickup_price' => 200.00,
                    'discounted_price' => null,
                    'cost_price' => 120.00,
                    'stock_quantity' => 0,
                    'last_restocked_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                $rambutanXlId = (int) $rambutanXl->id;
            }

            if (Schema::hasTable('suppliers')) {
                $michael = DB::table('suppliers')
                    ->whereRaw('LOWER(TRIM(name)) = ?', ['leahcim ainareb etapanac'])
                    ->first();

                if ($michael) {
                    if (Schema::hasTable('supplier_catalog_items')) {
                        DB::table('supplier_catalog_items')
                            ->where('supplier_id', $michael->id)
                            ->whereNull('plant_id')
                            ->whereRaw('LOWER(TRIM(name)) = ?', ['rambutan'])
                            ->whereRaw('LOWER(TRIM(COALESCE(size, ""))) = ?', ['xl'])
                            ->update(['plant_id' => $rambutanXlId, 'updated_at' => $now]);
                    }

                    if (Schema::hasTable('supplier_plant_prices')) {
                        $exists = DB::table('supplier_plant_prices')
                            ->where('supplier_id', $michael->id)
                            ->where('plant_id', $rambutanXlId)
                            ->exists();
                        if (! $exists) {
                            DB::table('supplier_plant_prices')->insert([
                                'supplier_id' => $michael->id,
                                'plant_id' => $rambutanXlId,
                                'unit_price' => 120.00,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ]);
                        }
                    }
                }
            }

            // 3. Move the 4 misplaced Rhose Lat XL stock counts (+ active FIFO lots)
            foreach (self::XL_STOCK_MOVES as $move) {
                $fromPlant = $findPlant($move['from']);
                $toPlant = $findPlant($move['to']);
                if (! $fromPlant || ! $toPlant) {
                    continue;
                }
                $fromQty = (int) $fromPlant->stock_quantity;
                $toQty = (int) $toPlant->stock_quantity;
                if ($fromQty <= 0 || $toQty !== 0) {
                    continue;
                }

                if (Schema::hasTable('inventory_stock_lots')) {
                    DB::table('inventory_stock_lots')
                        ->where('plant_id', $fromPlant->id)
                        ->where('remaining_qty', '>', 0)
                        ->update([
                            'plant_id' => $toPlant->id,
                            'unit_cost' => round($move['unit_cost'], 2),
                            'updated_at' => $now,
                        ]);
                }

                DB::table('plants')
                    ->where('id', $fromPlant->id)
                    ->update(['stock_quantity' => 0, 'updated_at' => $now]);
                DB::table('plants')
                    ->where('id', $toPlant->id)
                    ->update(['stock_quantity' => $fromQty, 'updated_at' => $now]);
            }

            // 4. Backfill plants.size for rows missing a size label (keep Garden Soil NULL)
            $smallSet = array_flip(array_map($norm, self::SMALL_PLANTS));
            $largeSet = array_flip(array_map($norm, self::LARGE_PLANTS));
            $xlSet = array_flip(array_map($norm, self::XL_PLANTS));
            $gardenSoilKey = $norm('Garden Soil');

            foreach (DB::table('plants')->select(['id', 'name', 'size'])->get() as $plant) {
                $currentSize = trim((string) ($plant->size ?? ''));
                if ($currentSize !== '') {
                    continue;
                }

                $key = $norm($plant->name);
                if ($key === $gardenSoilKey) {
                    continue;
                }

                $nextSize = match (true) {
                    isset($smallSet[$key]) => 'Small',
                    isset($largeSet[$key]) => 'Large',
                    isset($xlSet[$key]) => 'XL',
                    default => 'Medium',
                };

                DB::table('plants')
                    ->where('id', $plant->id)
                    ->update(['size' => $nextSize, 'updated_at' => $now]);
            }
        });
    }

    public function down(): void
    {
        // Data migration — no destructive rollback.
    }
};

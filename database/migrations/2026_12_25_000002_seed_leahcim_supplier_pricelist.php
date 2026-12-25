<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @var array<int, array{plant_name: string, unit_price: float, fallback_name: string, fallback_size: string}> */
    private const MATCHED_INVENTORY_PRICES = [
        ['plant_name' => 'Rambutan', 'unit_price' => 50.00, 'fallback_name' => 'Rambutan', 'fallback_size' => 'Medium'],
        ['plant_name' => 'Lanzones', 'unit_price' => 100.00, 'fallback_name' => 'Lanzones', 'fallback_size' => 'Medium'],
        ['plant_name' => 'Guimaras Mango Small', 'unit_price' => 90.00, 'fallback_name' => 'Guimaras Mango', 'fallback_size' => 'Small'],
        ['plant_name' => 'Chico', 'unit_price' => 120.00, 'fallback_name' => 'Chico', 'fallback_size' => 'Medium'],
        ['plant_name' => 'Bangkok Santol', 'unit_price' => 90.00, 'fallback_name' => 'Bangkok Santol', 'fallback_size' => 'Medium'],
        ['plant_name' => 'Kiat-kiat', 'unit_price' => 90.00, 'fallback_name' => 'Kiat-kiat', 'fallback_size' => 'Medium'],
        ['plant_name' => 'Ponkan', 'unit_price' => 90.00, 'fallback_name' => 'Ponkan', 'fallback_size' => 'Medium'],
        ['plant_name' => 'Red Guava', 'unit_price' => 90.00, 'fallback_name' => 'Red Guava', 'fallback_size' => 'Medium'],
        ['plant_name' => 'Guapple', 'unit_price' => 90.00, 'fallback_name' => 'Guapple', 'fallback_size' => 'Medium'],
        ['plant_name' => 'Avocado Cardinal', 'unit_price' => 120.00, 'fallback_name' => 'Avocado', 'fallback_size' => 'Medium'],
    ];

    /** @var array<int, array{name: string, size: string, unit_price: float}> */
    private const UNLISTED_AND_EXTRA_SIZES = [
        ['name' => 'Rambutan', 'size' => 'XL', 'unit_price' => 120.00],
        ['name' => 'Longkong Lanzones', 'size' => 'Medium', 'unit_price' => 100.00],
        ['name' => 'Duku Lanzones', 'size' => 'Medium', 'unit_price' => 100.00],
        ['name' => 'Catimon Mango', 'size' => 'Small', 'unit_price' => 90.00],
        ['name' => 'King Mango', 'size' => 'Small', 'unit_price' => 90.00],
        ['name' => 'Queen Mango', 'size' => 'Small', 'unit_price' => 90.00],
        ['name' => 'Apple Mango', 'size' => 'Small', 'unit_price' => 90.00],
        ['name' => 'Sweet Tamarind / Sampalok', 'size' => 'XL', 'unit_price' => 120.00],
        ['name' => 'Meyer Lemon', 'size' => 'XL', 'unit_price' => 120.00],
    ];

    public function up(): void
    {
        // Guard so empty RefreshDatabase test runs stay clean.
        if (! DB::table('plants')->exists()) {
            return;
        }

        DB::transaction(function (): void {
            $now = now()->toDateTimeString();

            $supplier = DB::table('suppliers')
                ->whereRaw('LOWER(TRIM(name)) = ?', ['leahcim ainareb etapanac'])
                ->first();

            if (! $supplier) {
                $supplierId = (int) DB::table('suppliers')->insertGetId([
                    'name' => 'Leahcim Ainareb Etapanac',
                    'contact_no' => null,
                    'location' => null,
                    'status' => 'active',
                    'notes' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                $supplierId = (int) $supplier->id;
            }

            $plantsByName = [];
            foreach (DB::table('plants')->select(['id', 'name'])->orderBy('id')->get() as $plant) {
                $key = mb_strtolower(trim((string) $plant->name));
                if (! isset($plantsByName[$key])) {
                    $plantsByName[$key] = (int) $plant->id;
                }
            }

            $existingPlantIds = DB::table('supplier_plant_prices')
                ->where('supplier_id', $supplierId)
                ->pluck('plant_id')
                ->map(fn ($id) => (int) $id)
                ->flip();

            $existingCatalogKeys = [];
            foreach (DB::table('supplier_catalog_items')
                ->where('supplier_id', $supplierId)
                ->select(['name', 'size'])
                ->get() as $item) {
                $key = mb_strtolower(trim((string) $item->name)).'|'.mb_strtolower(trim((string) ($item->size ?? '')));
                $existingCatalogKeys[$key] = true;
            }

            $insertCatalog = function (string $name, string $size, float $unitPrice) use (
                $supplierId,
                $now,
                &$existingCatalogKeys
            ): void {
                $key = mb_strtolower(trim($name)).'|'.mb_strtolower(trim($size));
                if (isset($existingCatalogKeys[$key])) {
                    return;
                }

                DB::table('supplier_catalog_items')->insert([
                    'supplier_id' => $supplierId,
                    'name' => $name,
                    'size' => $size,
                    'unit_price' => round($unitPrice, 2),
                    'plant_id' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $existingCatalogKeys[$key] = true;
            };

            foreach (self::MATCHED_INVENTORY_PRICES as $entry) {
                $lookupKey = mb_strtolower(trim($entry['plant_name']));
                $plantId = $plantsByName[$lookupKey] ?? null;

                if ($plantId === null) {
                    $insertCatalog($entry['fallback_name'], $entry['fallback_size'], $entry['unit_price']);
                    continue;
                }

                if ($existingPlantIds->has($plantId)) {
                    continue;
                }

                DB::table('supplier_plant_prices')->insert([
                    'supplier_id' => $supplierId,
                    'plant_id' => $plantId,
                    'unit_price' => round($entry['unit_price'], 2),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $existingPlantIds->put($plantId, true);
            }

            foreach (self::UNLISTED_AND_EXTRA_SIZES as $row) {
                $insertCatalog($row['name'], $row['size'], $row['unit_price']);
            }
        });
    }

    public function down(): void
    {
        $supplier = DB::table('suppliers')
            ->whereRaw('LOWER(TRIM(name)) = ?', ['leahcim ainareb etapanac'])
            ->first();

        if (! $supplier) {
            return;
        }

        $hasHistory = DB::table('restocks')->where('supplier_id', $supplier->id)->exists()
            || DB::table('delivery_sourcing_items')->where('supplier_id', $supplier->id)->exists()
            || DB::table('inventory_stock_lots')->where('supplier_id', $supplier->id)->exists();

        if (! $hasHistory) {
            DB::table('suppliers')->where('id', $supplier->id)->delete();
        }
    }
};

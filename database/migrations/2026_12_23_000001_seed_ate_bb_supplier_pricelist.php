<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Guard so empty RefreshDatabase test runs stay clean.
        if (! DB::table('plants')->exists()) {
            return;
        }

        DB::transaction(function (): void {
            $now = now()->toDateTimeString();

            $supplier = DB::table('suppliers')
                ->whereRaw('LOWER(TRIM(name)) = ?', ['ate bb'])
                ->first();

            if (! $supplier) {
                $supplierId = (int) DB::table('suppliers')->insertGetId([
                    'name' => 'Ate BB',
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

            $existingPlantIds = DB::table('supplier_plant_prices')
                ->where('supplier_id', $supplierId)
                ->pluck('plant_id')
                ->map(fn ($id) => (int) $id)
                ->flip();

            $plants = DB::table('plants')
                ->select(['id', 'cost_price', 'previous_cost_price'])
                ->orderBy('id')
                ->get();

            foreach ($plants as $plant) {
                $plantId = (int) $plant->id;
                if ($existingPlantIds->has($plantId)) {
                    continue;
                }

                $unitPrice = $plant->previous_cost_price !== null
                    ? round((float) $plant->previous_cost_price, 2)
                    : ($plant->cost_price !== null ? round((float) $plant->cost_price, 2) : null);

                if ($unitPrice === null) {
                    continue;
                }

                DB::table('supplier_plant_prices')->insert([
                    'supplier_id' => $supplierId,
                    'plant_id' => $plantId,
                    'unit_price' => $unitPrice,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });
    }

    public function down(): void
    {
        $supplier = DB::table('suppliers')
            ->whereRaw('LOWER(TRIM(name)) = ?', ['ate bb'])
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

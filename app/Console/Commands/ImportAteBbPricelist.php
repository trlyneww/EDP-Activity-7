<?php

namespace App\Console\Commands;

use App\Models\Plant;
use App\Models\Supplier;
use App\Models\SupplierPlantPrice;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportAteBbPricelist extends Command
{
    protected $signature = 'rootstock:import-ate-bb';

    protected $description = 'Create Ate BB supplier and populate its pricelist from plant costs (previous_cost_price when present, otherwise cost_price)';

    public function handle(): int
    {
        $fromPreviousCount = 0;
        $fromCurrentCount = 0;
        $skippedCount = 0;

        DB::transaction(function () use (&$fromPreviousCount, &$fromCurrentCount, &$skippedCount): void {
            $supplier = Supplier::whereRaw('LOWER(TRIM(name)) = ?', ['ate bb'])->first();
            if (! $supplier) {
                $supplier = Supplier::create([
                    'name' => 'Ate BB',
                    'status' => 'active',
                ]);
            }

            $plants = Plant::query()->orderBy('id')->get();

            foreach ($plants as $plant) {
                if ($plant->previous_cost_price !== null) {
                    $unitPrice = round((float) $plant->previous_cost_price, 2);
                    $fromPreviousCount++;
                } elseif ($plant->cost_price !== null) {
                    $unitPrice = round((float) $plant->cost_price, 2);
                    $fromCurrentCount++;
                } else {
                    $skippedCount++;
                    continue;
                }

                SupplierPlantPrice::updateOrCreate(
                    ['supplier_id' => $supplier->id, 'plant_id' => $plant->id],
                    ['unit_price' => $unitPrice]
                );
            }
        });

        $totalSaved = $fromPreviousCount + $fromCurrentCount;
        $this->info("Ate BB pricelist imported: {$totalSaved} plant price(s) saved ({$fromPreviousCount} from previous cost, {$fromCurrentCount} from current cost).");

        if ($skippedCount > 0) {
            $this->warn("Skipped {$skippedCount} plant(s) with no recorded cost.");
        }

        return self::SUCCESS;
    }
}

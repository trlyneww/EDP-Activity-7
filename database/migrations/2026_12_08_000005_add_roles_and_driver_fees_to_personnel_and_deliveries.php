<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personnel', function (Blueprint $table): void {
            $table->string('role', 40)->default('sales_handler')->index()->after('last_name');
            $table->decimal('default_commission_rate', 5, 4)->default(0.1000)->after('role');
            $table->decimal('default_trip_fee', 10, 2)->default(0.00)->after('default_commission_rate');
        });

        Schema::table('deliveries', function (Blueprint $table): void {
            $table->decimal('driver_fee', 10, 2)->default(0.00)->after('personnel_id');
            $table->decimal('other_expenses', 10, 2)->default(0.00)->after('driver_fee');
        });

        DB::table('personnel')
            ->whereRaw("LOWER(first_name) LIKE 'blanidel%' OR LOWER(first_name) LIKE 'blay%'")
            ->update([
                'role' => 'sales_handler',
                'default_commission_rate' => 0.1000,
                'default_trip_fee' => 0.00,
            ]);

        DB::table('personnel')
            ->whereRaw("LOWER(first_name) = 'cj' AND LOWER(last_name) = 'tuazon'")
            ->update([
                'role' => 'family_helper',
                'default_commission_rate' => 0.0000,
                'default_trip_fee' => 0.00,
            ]);
    }

    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table): void {
            $table->dropColumn(['driver_fee', 'other_expenses']);
        });

        Schema::table('personnel', function (Blueprint $table): void {
            $table->dropIndex(['role']);
            $table->dropColumn(['role', 'default_commission_rate', 'default_trip_fee']);
        });
    }
};

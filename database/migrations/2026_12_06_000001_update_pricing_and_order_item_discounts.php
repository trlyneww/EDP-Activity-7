<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('plants', 'reseller_price')) {
            DB::table('plants')
                ->whereNull('pickup_price')
                ->whereNotNull('reseller_price')
                ->update(['pickup_price' => DB::raw('reseller_price')]);

            Schema::table('plants', function (Blueprint $table) {
                $table->renameColumn('reseller_price', 'discounted_price');
            });
        }

        DB::table('orders')
            ->where('price_type', 'reseller')
            ->update(['price_type' => 'pickup']);

        if (! Schema::hasColumn('order_items', 'item_discount')) {
            Schema::table('order_items', function (Blueprint $table) {
                $table->decimal('item_discount', 12, 2)->default(0)->after('unit_price');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('order_items', 'item_discount')) {
            Schema::table('order_items', function (Blueprint $table) {
                $table->dropColumn('item_discount');
            });
        }

        if (Schema::hasColumn('plants', 'discounted_price')) {
            Schema::table('plants', function (Blueprint $table) {
                $table->renameColumn('discounted_price', 'reseller_price');
            });
        }
    }
};

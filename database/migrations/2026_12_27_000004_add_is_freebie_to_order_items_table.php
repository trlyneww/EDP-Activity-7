<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('order_items', 'is_freebie')) {
            Schema::table('order_items', function (Blueprint $table): void {
                $table->boolean('is_freebie')->default(false)->after('item_discount');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('order_items', 'is_freebie')) {
            Schema::table('order_items', function (Blueprint $table): void {
                $table->dropColumn('is_freebie');
            });
        }
    }
};

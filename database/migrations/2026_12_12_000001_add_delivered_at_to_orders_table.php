<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('delivered_at', 30)->nullable()->after('ordered_at');
        });

        $rows = DB::table('orders')
            ->join('deliveries', 'deliveries.id', '=', 'orders.delivery_id')
            ->where('orders.status', 'delivered')
            ->whereNull('orders.delivered_at')
            ->select(['orders.id', 'deliveries.delivery_date'])
            ->get();

        foreach ($rows as $row) {
            DB::table('orders')
                ->where('id', $row->id)
                ->update(['delivered_at' => $row->delivery_date]);
        }
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('delivered_at');
        });
    }
};

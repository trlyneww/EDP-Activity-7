<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->foreignId('secondary_personnel_id')
                ->nullable()
                ->after('personnel_id')
                ->constrained('personnel')
                ->nullOnDelete();
            $table->decimal('secondary_commission_rate', 5, 4)
                ->default(0.0000)
                ->after('commission_rate');
            $table->decimal('secondary_commission_amount', 10, 2)
                ->default(0.00)
                ->after('commission_amount');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('secondary_personnel_id');
            $table->dropColumn(['secondary_commission_rate', 'secondary_commission_amount']);
        });
    }
};

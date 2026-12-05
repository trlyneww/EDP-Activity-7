<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')
                ->constrained('customers')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
            $table->foreignId('personnel_id')
                ->nullable()
                ->constrained('personnel')
                ->nullOnDelete()
                ->cascadeOnUpdate();
            $table->timestamp('ordered_at')->index();
            $table->string('status')->default('will_order')->index();
            $table->decimal('order_discount', 12, 2)->default(0);
            $table->string('price_type')->default('retail');
            $table->decimal('commission_amount', 12, 2)->default(0);
            $table->decimal('commission_rate', 5, 4)->default(0.10);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};

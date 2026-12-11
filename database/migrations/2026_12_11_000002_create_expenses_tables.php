<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->timestamps();
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->string('expense_date', 10)->index();
            $table->foreignId('expense_category_id')->constrained('expense_categories')->restrictOnDelete();
            $table->foreignId('delivery_id')->nullable()->constrained('deliveries')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('description', 255)->nullable();
            $table->timestamps();
        });

        $now = now();
        $defaults = [
            'Fuel / Gas',
            'Meals',
            'Tolls & Parking',
            'Helper / Labor',
            'Vehicle / Repair',
            'Nursery Supplies',
            'Utilities',
            'Packaging',
            'Other',
        ];

        foreach ($defaults as $name) {
            DB::table('expense_categories')->insert([
                'name' => $name,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $otherCategoryId = DB::table('expense_categories')->where('name', 'Other')->value('id');
        if ($otherCategoryId) {
            $tripsWithExpenses = DB::table('deliveries')
                ->where('other_expenses', '>', 0)
                ->get(['id', 'delivery_date', 'other_expenses']);

            foreach ($tripsWithExpenses as $trip) {
                DB::table('expenses')->insert([
                    'expense_date' => $trip->delivery_date ?: $now->toDateString(),
                    'expense_category_id' => $otherCategoryId,
                    'delivery_id' => $trip->id,
                    'user_id' => null,
                    'amount' => $trip->other_expenses,
                    'description' => 'Recorded trip expenses',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('expense_categories');
    }
};

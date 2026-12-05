<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('export_history', function (Blueprint $table) {
            $table->id();
            $table->string('file_name');
            $table->string('report_type')->index();
            $table->binary('file_data');
            $table->foreignId('exported_by_user_id')
                ->constrained('users')
                ->cascadeOnDelete();
            $table->timestamp('exported_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('export_history');
    }
};

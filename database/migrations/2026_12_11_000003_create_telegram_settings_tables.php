<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('enabled')->default(false);
            $table->text('bot_token')->nullable();
            $table->string('bot_username', 100)->nullable();
            $table->string('bot_name', 120)->nullable();
            $table->json('last_detected_chats')->nullable();
            $table->timestamps();
        });

        Schema::create('telegram_routes', function (Blueprint $table) {
            $table->id();
            $table->string('route_key', 60)->unique();
            $table->string('label', 80);
            $table->string('chat_id', 64)->nullable();
            $table->string('chat_title', 150)->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });

        Schema::create('telegram_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->string('route_key', 60);
            $table->string('chat_id', 64)->nullable();
            $table->string('chat_title', 150)->nullable();
            $table->string('status', 20);
            $table->string('error_message', 500)->nullable();
            $table->timestamp('sent_at');
            $table->timestamps();
        });

        $now = now();
        $routes = [
            ['route_key' => 'pickup', 'label' => 'Pick-up (Will Pickup)'],
            ['route_key' => 'no_address', 'label' => 'No Address (Will Order)'],
            ['route_key' => 'area:Albay', 'label' => 'Albay'],
            ['route_key' => 'area:Sorsogon', 'label' => 'Sorsogon'],
            ['route_key' => 'area:Camarines Sur', 'label' => 'Camarines Sur'],
            ['route_key' => 'area:Camarines Sur (Partido)', 'label' => 'Camarines Sur (Partido)'],
            ['route_key' => 'area:Camarines Norte', 'label' => 'Camarines Norte'],
            ['route_key' => 'area:Catanduanes', 'label' => 'Catanduanes'],
            ['route_key' => 'area:Masbate', 'label' => 'Masbate'],
            ['route_key' => 'area:Other', 'label' => 'Other Areas'],
        ];

        foreach ($routes as $route) {
            DB::table('telegram_routes')->insert([
                'route_key' => $route['route_key'],
                'label' => $route['label'],
                'chat_id' => null,
                'chat_title' => null,
                'enabled' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_logs');
        Schema::dropIfExists('telegram_routes');
        Schema::dropIfExists('telegram_settings');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Статистика симуляции по дням: сколько хотели купить, сколько продали, сколько спроса упущено.
        // Это данные для адаптации спроса и для графиков.
        Schema::create('daily_stats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('game_day');
            $table->unsignedInteger('demand')->default(0);
            $table->unsignedInteger('sold')->default(0);
            $table->unsignedInteger('lost')->default(0);

            $table->unique(['store_id', 'product_id', 'game_day']);
            $table->index(['game_id', 'game_day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_stats');
    }
};

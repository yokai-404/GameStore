<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Текущие параметры адаптации: коэффициент спроса по товару и магазину (в промилле, 1000 = ×1,000).
        Schema::create('adaptation_params', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('multiplier_permille')->default(1000);
            $table->unsignedInteger('observations')->default(0);
            $table->unsignedInteger('updated_day')->default(0);

            $table->unique(['store_id', 'product_id']);
        });

        // Журнал адаптации: что изменилось и по каким данным (плюс записи о сбросе).
        Schema::create('adaptation_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('game_day');
            $table->string('kind'); // update | reset
            $table->unsignedInteger('old_permille')->nullable();
            $table->unsignedInteger('new_permille')->nullable();
            $table->unsignedInteger('demand')->nullable();
            $table->unsignedInteger('sold')->nullable();
            $table->unsignedInteger('lost')->nullable();
            $table->unsignedInteger('fill_permille')->nullable();
            $table->string('note', 500)->nullable();

            $table->index(['game_id', 'game_day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('adaptation_logs');
        Schema::dropIfExists('adaptation_params');
    }
};

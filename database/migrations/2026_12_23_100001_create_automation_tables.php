<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Правило: «если остаток товара в магазине меньше порога, заказать столько-то штук».
        Schema::create('automation_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('threshold');
            $table->unsignedInteger('order_quantity');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['store_id', 'product_id']);
        });

        // Журнал срабатываний: когда правило сработало и что изменило. Пишется только при срабатывании.
        Schema::create('automation_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id')->constrained()->cascadeOnDelete();
            $table->foreignId('rule_id')->nullable()->constrained('automation_rules')->nullOnDelete();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('game_day');
            $table->string('status'); // ordered | skipped_funds | failed
            $table->unsignedInteger('stock_before');
            $table->unsignedInteger('stock_after')->nullable();
            $table->unsignedInteger('quantity_ordered')->default(0);
            $table->bigInteger('cost')->default(0);
            $table->bigInteger('cash_before');
            $table->bigInteger('cash_after')->nullable();
            $table->unsignedBigInteger('operation_id')->nullable();
            $table->string('message', 500);
            $table->timestamp('created_at')->nullable();

            $table->index(['game_id', 'game_day']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_runs');
        Schema::dropIfExists('automation_rules');
    }
};

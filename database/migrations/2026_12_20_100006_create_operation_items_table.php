<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operation_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('operation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('quantity');
            $table->bigInteger('unit_price');
            $table->bigInteger('line_total');
            $table->integer('stock_delta');
            $table->integer('stock_after');

            $table->index('product_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operation_items');
    }
};

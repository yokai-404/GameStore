<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('emoji')->nullable();
            $table->bigInteger('base_purchase_price');
            $table->bigInteger('base_sale_price');
            $table->unsignedInteger('base_demand')->default(10);
            $table->string('unlock_stage')->default('kiosk');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};

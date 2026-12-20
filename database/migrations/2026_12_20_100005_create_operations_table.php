<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('type'); // purchase|sale|withdrawal|rent|expansion
            $table->unsignedInteger('game_day');
            $table->bigInteger('cash_delta');
            $table->bigInteger('cash_after');
            $table->bigInteger('owner_delta')->default(0);
            $table->string('source')->default('player'); // player|auto|simulation
            $table->string('note')->nullable();
            $table->timestamp('created_at')->nullable(); // updated_at намеренно нет: журнал неизменяемый

            $table->index(['store_id', 'game_day']);
            $table->index('type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operations');
    }
};

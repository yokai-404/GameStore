<?php

use App\Models\Game;
use App\Models\Store;
use Database\Seeders\GameSeeder;

beforeEach(function () {
    $this->seed(GameSeeder::class);
    $this->store = Store::first();
});

it('GET /api/progression отдаёт этап и условия перехода', function () {
    $this->getJson('/api/progression')
        ->assertOk()
        ->assertJsonPath('stage', 'kiosk')
        ->assertJsonPath('stage_label', 'Ларёк')
        ->assertJsonPath('metrics.revenue', 0)
        ->assertJsonPath('next.target_stage', 'shop')
        ->assertJsonPath('next.can_advance', false)
        ->assertJsonCount(3, 'next.requirements');
});

it('POST /api/progression/shop без выполненных условий возвращает 422 с объяснением', function () {
    $response = $this->postJson('/api/progression/shop', ['store_id' => $this->store->id])
        ->assertStatus(422)
        ->assertJsonPath('error', 'StageRequirementException');

    expect($response->json('message'))->toContain('Условия перехода не выполнены')->toContain('выручка');
});

it('POST /api/stores из ларька отклоняется', function () {
    $this->postJson('/api/stores', ['payer_store_id' => $this->store->id])
        ->assertStatus(422)
        ->assertJsonPath('error', 'InvalidOperationException');
});

it('POST /api/simulate прогоняет дни и валидирует вход', function () {
    $this->postJson('/api/simulate', ['days' => 3, 'seed' => 5])
        ->assertOk()
        ->assertJsonPath('days', 3)
        ->assertJsonPath('seed', 5)
        ->assertJsonPath('from_day', 1)
        ->assertJsonPath('to_day', 3)
        ->assertJsonCount(3, 'per_day');

    expect(Game::first()->current_day)->toBe(4);

    $this->postJson('/api/simulate', ['days' => 0])->assertStatus(422)->assertJsonValidationErrors(['days']);
    $this->postJson('/api/simulate', ['days' => 9999])->assertStatus(422)->assertJsonValidationErrors(['days']);
    $this->postJson('/api/simulate', [])->assertStatus(422)->assertJsonValidationErrors(['days']);
});

it('POST /api/stores/{id}/transfer переводит деньги между магазинами', function () {
    $second = Store::create(['game_id' => $this->store->game_id, 'name' => 'Второй', 'type' => 'shop', 'cash' => 0, 'opened_day' => 1]);

    $this->postJson("/api/stores/{$this->store->id}/transfer", ['to_store_id' => $second->id, 'amount' => 100_000])
        ->assertCreated()
        ->assertJsonPath('out.type', 'transfer')
        ->assertJsonPath('out.cash_delta', -100_000)
        ->assertJsonPath('in.cash_delta', 100_000);

    expect($second->fresh()->cash)->toBe(100_000);

    $this->postJson("/api/stores/{$this->store->id}/transfer", ['to_store_id' => $this->store->id, 'amount' => 1000])
        ->assertStatus(422);
});

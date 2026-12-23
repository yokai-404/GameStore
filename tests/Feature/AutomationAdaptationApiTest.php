<?php

use App\Models\Game;
use App\Models\Product;
use App\Models\Store;
use Database\Seeders\GameSeeder;

beforeEach(function () {
    $this->seed(GameSeeder::class);
    $this->store = Store::first();
    $this->bread = Product::where('name', 'Хлеб')->first();
});

function ruleBody($test, array $override = []): array
{
    return array_merge([
        'store_id' => $test->store->id,
        'product_id' => $test->bread->id,
        'threshold' => 10,
        'order_quantity' => 20,
    ], $override);
}

it('правило автозаказа недоступно в ларьке', function () {
    $this->getJson('/api/automation/rules')->assertOk()->assertJsonPath('available', false);

    $this->postJson('/api/automation/rules', ruleBody($this))
        ->assertStatus(422)
        ->assertJsonPath('error', 'InvalidOperationException');
});

it('создаёт, обновляет и удаляет правило', function () {
    Game::first()->update(['stage' => 'shop']);

    $created = $this->postJson('/api/automation/rules', ruleBody($this))
        ->assertCreated()
        ->assertJsonPath('threshold', 10)
        ->assertJsonPath('is_active', true)
        ->assertJsonPath('product_name', 'Хлеб');

    $this->postJson('/api/automation/rules', ruleBody($this, ['threshold' => 15]))
        ->assertOk()
        ->assertJsonPath('threshold', 15);

    $this->getJson('/api/automation/rules')
        ->assertOk()
        ->assertJsonPath('available', true)
        ->assertJsonCount(1, 'rules')
        ->assertJsonPath('rules.0.current_stock', 0)
        ->assertJsonPath('rules.0.would_trigger', true);

    $this->deleteJson('/api/automation/rules/'.$created->json('id'))->assertOk()->assertJsonPath('deleted', true);
    $this->getJson('/api/automation/rules')->assertJsonCount(0, 'rules');
});

it('валидирует правило', function () {
    Game::first()->update(['stage' => 'shop']);

    $this->postJson('/api/automation/rules', ruleBody($this, ['threshold' => -1]))
        ->assertStatus(422)->assertJsonValidationErrors(['threshold']);
    $this->postJson('/api/automation/rules', ruleBody($this, ['order_quantity' => 0]))
        ->assertStatus(422)->assertJsonValidationErrors(['order_quantity']);
    $this->postJson('/api/automation/rules', ['store_id' => 999])
        ->assertStatus(422)->assertJsonValidationErrors(['store_id', 'product_id']);
});

it('POST /api/automation/run срабатывает сейчас и пишет журнал с изменением остатка и денег', function () {
    Game::first()->update(['stage' => 'shop']);

    $this->postJson("/api/stores/{$this->store->id}/purchase", ['items' => [['product_id' => $this->bread->id, 'quantity' => 3]]])
        ->assertCreated();
    $this->postJson('/api/automation/rules', ruleBody($this))->assertCreated();

    $this->postJson('/api/automation/run')
        ->assertOk()
        ->assertJsonPath('checked', 1)
        ->assertJsonPath('ordered', 1)
        ->assertJsonPath('spent', 50_000)
        ->assertJsonPath('runs.0.status', 'ordered')
        ->assertJsonPath('runs.0.stock_before', 3)
        ->assertJsonPath('runs.0.stock_after', 23);

    $this->getJson('/api/automation/runs')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.quantity_ordered', 20)
        ->assertJsonPath('data.0.status_label', 'Заказано');

    $this->getJson('/api/operations?source=auto')->assertJsonPath('meta.total', 1);

    // второй запуск: остаток 23 >= порога, правило не срабатывает
    $this->postJson('/api/automation/run')->assertOk()->assertJsonPath('ordered', 0);
    $this->getJson('/api/automation/runs')->assertJsonPath('meta.total', 1);
    $this->getJson('/api/automation/runs?status=bogus')->assertStatus(422);
});

it('GET /api/adaptation показывает параметры, начальные значения и правило', function () {
    $this->getJson('/api/adaptation')
        ->assertOk()
        ->assertJsonPath('initial_permille', 1000)
        ->assertJsonPath('min_permille', 500)
        ->assertJsonPath('max_permille', 2000)
        ->assertJsonCount(5, 'params')
        ->assertJsonPath('params.0.multiplier_permille', 1000)
        ->assertJsonPath('params.0.changed', false);
});

it('симуляция меняет параметры адаптации, журнал объясняет почему, сброс возвращает начальные', function () {
    $this->postJson("/api/stores/{$this->store->id}/purchase", ['items' => [
        ['product_id' => $this->bread->id, 'quantity' => 20],
    ]])->assertCreated();

    $this->postJson('/api/simulate', ['days' => 3, 'seed' => 3])->assertOk();

    $state = $this->getJson('/api/adaptation')->assertOk();
    expect(collect($state->json('params'))->contains(fn ($p) => $p['changed']))->toBeTrue();

    $log = $this->getJson('/api/adaptation/log')->assertOk();
    expect($log->json('meta.total'))->toBeGreaterThan(0)
        ->and($log->json('data.0.message'))->toContain('спрос ×');

    $this->postJson('/api/adaptation/reset')
        ->assertOk()
        ->assertJsonPath('reset', true)
        ->assertJsonPath('state.params.0.multiplier_permille', 1000);

    $this->getJson('/api/adaptation/log?kind=reset')->assertJsonPath('meta.total', 1);
    $this->getJson('/api/adaptation/log?kind=bogus')->assertStatus(422);

    // операции после сброса на месте
    $this->getJson('/api/reconciliation')->assertOk()->assertJsonPath('ok', true);
});

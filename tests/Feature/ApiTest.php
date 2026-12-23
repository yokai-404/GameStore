<?php

use App\Models\Product;
use App\Models\Store;
use Database\Seeders\GameSeeder;

beforeEach(function () {
    $this->seed(GameSeeder::class);
    $this->store = Store::first();
    $this->bread = Product::where('name', 'Хлеб')->first();
});

function tradeBody(int $productId, int $qty): array
{
    return ['items' => [['product_id' => $productId, 'quantity' => $qty]]];
}

it('GET /api/state отдаёт игру, магазины и остатки', function () {
    $this->getJson('/api/state')
        ->assertOk()
        ->assertJsonPath('game.current_day', 1)
        ->assertJsonPath('game.stage', 'kiosk')
        ->assertJsonPath('stores.0.cash', 1_000_000)
        ->assertJsonCount(5, 'stores.0.stocks');
});

it('POST purchase проводит закупку и показывает изменение денег и остатка', function () {
    $this->postJson("/api/stores/{$this->store->id}/purchase", tradeBody($this->bread->id, 10))
        ->assertCreated()
        ->assertJsonPath('data.type', 'purchase')
        ->assertJsonPath('data.cash_delta', -25_000)
        ->assertJsonPath('data.cash_after', 975_000)
        ->assertJsonPath('data.items.0.stock_delta', 10)
        ->assertJsonPath('data.items.0.stock_after', 10);
});

it('продажа товара, которого нет, возвращает 422 с понятным текстом и ничего не меняет', function () {
    $response = $this->postJson("/api/stores/{$this->store->id}/sale", tradeBody($this->bread->id, 3))
        ->assertStatus(422)
        ->assertJsonPath('error', 'InsufficientStockException');

    expect($response->json('message'))->toContain('Хлеб')->toContain('нужно 3');
    expect($this->store->fresh()->cash)->toBe(1_000_000);
});

it('закупка без денег возвращает 422 с цифрами', function () {
    $this->store->update(['cash' => 10_000]);

    $response = $this->postJson("/api/stores/{$this->store->id}/purchase", tradeBody($this->bread->id, 10))
        ->assertStatus(422)
        ->assertJsonPath('error', 'InsufficientFundsException');

    expect($response->json('message'))->toContain('250,00')->toContain('100,00')->toContain('150,00');
});

it('POST withdraw переводит деньги владельцу', function () {
    $this->postJson("/api/stores/{$this->store->id}/withdraw", ['amount' => 300_000, 'note' => 'Себе'])
        ->assertCreated()
        ->assertJsonPath('data.type', 'withdrawal')
        ->assertJsonPath('data.owner_delta', 300_000);

    $this->getJson('/api/state')
        ->assertJsonPath('game.owner_wallet', 300_000)
        ->assertJsonPath('stores.0.cash', 700_000);
});

it('валидирует входные данные', function () {
    $this->postJson("/api/stores/{$this->store->id}/purchase", ['items' => []])
        ->assertStatus(422)->assertJsonValidationErrors(['items']);

    $this->postJson("/api/stores/{$this->store->id}/purchase", tradeBody($this->bread->id, 0))
        ->assertStatus(422)->assertJsonValidationErrors(['items.0.quantity']);

    $this->postJson("/api/stores/{$this->store->id}/purchase", tradeBody(99999, 1))
        ->assertStatus(422)->assertJsonValidationErrors(['items.0.product_id']);

    $this->postJson("/api/stores/{$this->store->id}/withdraw", ['amount' => 0])
        ->assertStatus(422)->assertJsonValidationErrors(['amount']);
});

it('журнал операций: фильтры, поиск, порядок и пагинация', function () {
    $this->postJson("/api/stores/{$this->store->id}/purchase", tradeBody($this->bread->id, 10));
    $this->postJson("/api/stores/{$this->store->id}/sale", tradeBody($this->bread->id, 4));
    $this->postJson("/api/stores/{$this->store->id}/withdraw", ['amount' => 100_000]);

    $this->getJson('/api/operations')
        ->assertOk()
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('data.0.type', 'withdrawal'); // новые сверху

    $this->getJson('/api/operations?order=asc')->assertJsonPath('data.0.type', 'purchase');
    $this->getJson('/api/operations?type=sale')->assertJsonPath('meta.total', 1);
    $this->getJson('/api/operations?product_id='.$this->bread->id)->assertJsonPath('meta.total', 2);
    $this->getJson('/api/operations?'.http_build_query(['q' => 'Хлеб']))->assertJsonPath('meta.total', 2);
    $this->getJson('/api/operations?per_page=2')->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 3);
    $this->getJson('/api/operations?type=bogus')->assertStatus(422);
});

it('GET /api/report считает период и отделяет вывод', function () {
    $this->postJson("/api/stores/{$this->store->id}/purchase", tradeBody($this->bread->id, 10));
    $this->postJson("/api/stores/{$this->store->id}/sale", tradeBody($this->bread->id, 4));
    $this->postJson("/api/stores/{$this->store->id}/withdraw", ['amount' => 100_000]);

    $this->getJson('/api/report')
        ->assertOk()
        ->assertJsonPath('revenue', 16_000)
        ->assertJsonPath('expenses', 25_000)
        ->assertJsonPath('result', -9_000)
        ->assertJsonPath('withdrawals', 100_000);

    $this->getJson('/api/report?from_day=5')->assertStatus(422); // конец (текущий день 1) раньше начала
});

it('GET /api/reconciliation сходится после операций', function () {
    $this->postJson("/api/stores/{$this->store->id}/purchase", tradeBody($this->bread->id, 10));
    $this->postJson("/api/stores/{$this->store->id}/sale", tradeBody($this->bread->id, 4));
    $this->postJson("/api/stores/{$this->store->id}/withdraw", ['amount' => 100_000]);

    $this->getJson('/api/reconciliation')
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('operations_count', 3)
        ->assertJsonCount(5, 'checks');
});

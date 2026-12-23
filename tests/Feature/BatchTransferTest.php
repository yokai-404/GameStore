<?php

use App\Exceptions\InsufficientFundsException;
use App\Exceptions\InvalidOperationException;
use App\Models\Game;
use App\Models\Operation;
use App\Models\Product;
use App\Models\Store;
use App\Services\OperationService;
use App\Services\ReconciliationService;
use App\Services\ReportService;
use Database\Seeders\GameSeeder;

beforeEach(function () {
    $this->seed(GameSeeder::class);
    $this->ops = app(OperationService::class);
    $this->recon = app(ReconciliationService::class);
    $this->reports = app(ReportService::class);
    $this->store = Store::first();
    $this->game = Game::first();
    $this->bread = Product::where('name', 'Хлеб')->first();   // 25 / 40 ₽
    $this->milk = Product::where('name', 'Молоко')->first();  // 60 / 85 ₽
});

it('пакетная продажа: каждая корзина отдельная операция, нехватка товара это упущенный спрос', function () {
    $this->ops->purchase($this->store, [[$this->bread->id, 10], [$this->milk->id, 5]]); // -250 ₽ и -300 ₽

    $result = $this->ops->sellBatch($this->store, [
        [$this->bread->id => 3, $this->milk->id => 2],  // продаётся целиком: 120 ₽ + 170 ₽
        [$this->bread->id => 9],                        // осталось 7: продаём 7, упущено 2
        [$this->milk->id => 4],                         // осталось 3: продаём 3, упущено 1
        [$this->bread->id => 5],                        // хлеба нет: операции нет, упущено 5
    ]);

    expect($result['operations'])->toBe(3)
        ->and($result['revenue'])->toBe(29_000 + 28_000 + 25_500)
        ->and($result['sold'])->toBe([$this->bread->id => 10, $this->milk->id => 5])
        ->and($result['lost'])->toBe([$this->bread->id => 7, $this->milk->id => 1]);

    expect($this->store->fresh()->cash)->toBe(1_000_000 - 25_000 - 30_000 + 82_500)
        ->and(Operation::count())->toBe(4) // закупка + 3 продажи
        ->and(Operation::where('source', 'simulation')->count())->toBe(3);

    $first = Operation::where('source', 'simulation')->orderBy('id')->first();

    expect($first->type)->toBe('sale')
        ->and($first->items)->toHaveCount(2)
        ->and($first->items->firstWhere('product_id', $this->bread->id)->stock_after)->toBe(7)
        ->and($first->items->firstWhere('product_id', $this->milk->id)->stock_after)->toBe(3);

    expect($this->recon->reconcile($this->game->fresh())['ok'])->toBeTrue();
});

it('пакетная продажа без товара ничего не пишет', function () {
    $result = $this->ops->sellBatch($this->store, [[$this->bread->id => 5]]);

    expect($result['operations'])->toBe(0)
        ->and($result['revenue'])->toBe(0)
        ->and($result['lost'])->toBe([$this->bread->id => 5])
        ->and(Operation::count())->toBe(0)
        ->and($this->store->fresh()->cash)->toBe(1_000_000);
});

it('перевод между магазинами не выручка и не расход, итоги сходятся', function () {
    $second = Store::create(['game_id' => $this->game->id, 'name' => 'Второй', 'type' => 'shop', 'cash' => 0, 'opened_day' => 1]);

    $result = $this->ops->transfer($this->store, $second, 100_000, 'Стартовые деньги');

    expect($this->store->fresh()->cash)->toBe(900_000)
        ->and($second->fresh()->cash)->toBe(100_000)
        ->and($result['out']->cash_delta)->toBe(-100_000)
        ->and($result['in']->cash_delta)->toBe(100_000)
        ->and($result['out']->type)->toBe('transfer')
        ->and($result['in']->cash_after)->toBe(100_000);

    $report = $this->reports->report($this->game);

    expect($report['revenue'])->toBe(0)
        ->and($report['expenses'])->toBe(0)
        ->and($report['by_type']['transfer'])->toBe(2);

    expect($this->recon->reconcile($this->game->fresh())['ok'])->toBeTrue();
});

it('перевод: нельзя в тот же магазин и нельзя больше, чем есть', function () {
    $second = Store::create(['game_id' => $this->game->id, 'name' => 'Второй', 'type' => 'shop', 'cash' => 0, 'opened_day' => 1]);

    expect(fn () => $this->ops->transfer($this->store, $this->store, 1_000))
        ->toThrow(InvalidOperationException::class);

    expect(fn () => $this->ops->transfer($this->store, $second, 5_000_000))
        ->toThrow(InsufficientFundsException::class, 'не хватает');

    expect($this->store->fresh()->cash)->toBe(1_000_000)
        ->and($second->fresh()->cash)->toBe(0)
        ->and(Operation::count())->toBe(0);
});

it('расширение это расход магазина без товаров', function () {
    $op = $this->ops->expand($this->store, 20_000, 'Тест');

    expect($op->type)->toBe('expansion')
        ->and($op->cash_delta)->toBe(-20_000)
        ->and($this->store->fresh()->cash)->toBe(980_000)
        ->and($this->reports->report($this->game)['expansion'])->toBe(20_000)
        ->and($this->reports->report($this->game)['expenses'])->toBe(20_000);

    expect(fn () => $this->ops->expand($this->store, 99_000_000))
        ->toThrow(InsufficientFundsException::class);
});

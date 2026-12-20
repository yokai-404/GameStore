<?php

use App\Exceptions\GameRuleException;
use App\Exceptions\InsufficientFundsException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\InvalidOperationException;
use App\Models\Game;
use App\Models\Operation;
use App\Models\OperationItem;
use App\Models\Product;
use App\Models\Stock;
use App\Models\Store;
use App\Services\OperationService;
use Database\Seeders\GameSeeder;

beforeEach(function () {
    $this->seed(GameSeeder::class);
    $this->service = app(OperationService::class);
    $this->store = Store::first();
    $this->game = Game::first();
    $this->bread = Product::where('name', 'Хлеб')->first();   // 25 ₽ / 40 ₽
    $this->milk = Product::where('name', 'Молоко')->first();  // 60 ₽ / 85 ₽
});

function stockOf(Store $store, Product $product): int
{
    return Stock::where('store_id', $store->id)->where('product_id', $product->id)->value('quantity');
}

it('закупка списывает деньги и увеличивает остаток', function () {
    $op = $this->service->purchase($this->store, [[$this->bread->id, 10]]);

    expect($this->store->fresh()->cash)->toBe(1_000_000 - 25_000)
        ->and(stockOf($this->store, $this->bread))->toBe(10)
        ->and($op->type)->toBe('purchase')
        ->and($op->cash_delta)->toBe(-25_000)
        ->and($op->cash_after)->toBe(975_000)
        ->and($op->items)->toHaveCount(1)
        ->and($op->items[0]->line_total)->toBe(25_000)
        ->and($op->items[0]->stock_delta)->toBe(10)
        ->and($op->items[0]->stock_after)->toBe(10);
});

it('закупка без денег отклоняется и ничего не меняет', function () {
    $this->store->update(['cash' => 10_000]); // 100 ₽, нужно 250 ₽

    expect(fn () => $this->service->purchase($this->store, [[$this->bread->id, 10]]))
        ->toThrow(InsufficientFundsException::class, '250,00');

    try {
        $this->service->purchase($this->store, [[$this->bread->id, 10]]);
    } catch (InsufficientFundsException $e) {
        expect($e->getMessage())->toContain('100,00')->toContain('150,00');
    }

    expect($this->store->fresh()->cash)->toBe(10_000)
        ->and(stockOf($this->store, $this->bread))->toBe(0)
        ->and(Operation::count())->toBe(0);
});

it('продажа увеличивает деньги и уменьшает остаток', function () {
    $this->service->purchase($this->store, [[$this->bread->id, 10]]);
    $op = $this->service->sale($this->store, [[$this->bread->id, 4]]);

    expect($this->store->fresh()->cash)->toBe(975_000 + 16_000)
        ->and(stockOf($this->store, $this->bread))->toBe(6)
        ->and($op->cash_delta)->toBe(16_000)
        ->and($op->items[0]->stock_delta)->toBe(-4)
        ->and($op->items[0]->stock_after)->toBe(6);
});

it('нельзя продать товар, которого нет', function () {
    $this->service->purchase($this->store, [[$this->bread->id, 3]]);
    $cash = $this->store->fresh()->cash;

    expect(fn () => $this->service->sale($this->store, [[$this->bread->id, 5]]))
        ->toThrow(InsufficientStockException::class, 'Хлеб');

    expect($this->store->fresh()->cash)->toBe($cash)
        ->and(stockOf($this->store, $this->bread))->toBe(3)
        ->and(Operation::count())->toBe(1);
});

it('продажа из нескольких позиций отклоняется целиком', function () {
    $this->service->purchase($this->store, [[$this->bread->id, 5]]); // молока нет
    $cash = $this->store->fresh()->cash;

    expect(fn () => $this->service->sale($this->store, [
        [$this->bread->id, 1],
        [$this->milk->id, 1],
    ]))->toThrow(InsufficientStockException::class);

    expect(stockOf($this->store, $this->bread))->toBe(5)
        ->and($this->store->fresh()->cash)->toBe($cash);
});

it('отклоняет нулевое и отрицательное количество', function () {
    expect(fn () => $this->service->purchase($this->store, [[$this->bread->id, 0]]))
        ->toThrow(InvalidOperationException::class);
    expect(fn () => $this->service->sale($this->store, [[$this->bread->id, -2]]))
        ->toThrow(InvalidOperationException::class);
    expect(Operation::count())->toBe(0);
});

it('вывод денег идёт в кошелёк владельца и не расход магазина', function () {
    $op = $this->service->withdraw($this->store, 300_000, 'Забрал себе');

    expect($this->store->fresh()->cash)->toBe(700_000)
        ->and($this->game->fresh()->owner_wallet)->toBe(300_000)
        ->and($op->type)->toBe('withdrawal')
        ->and($op->cash_delta)->toBe(-300_000)
        ->and($op->owner_delta)->toBe(300_000)
        ->and($op->items)->toHaveCount(0);
});

it('вывод больше остатка денег отклоняется', function () {
    expect(fn () => $this->service->withdraw($this->store, 2_000_000))
        ->toThrow(InsufficientFundsException::class);

    expect($this->game->fresh()->owner_wallet)->toBe(0)
        ->and($this->store->fresh()->cash)->toBe(1_000_000);
});

it('аренда списывает деньги магазина', function () {
    $op = $this->service->payRent($this->store, 50_000);

    expect($this->store->fresh()->cash)->toBe(950_000)
        ->and($op->type)->toBe('rent')
        ->and($op->owner_delta)->toBe(0);
});

it('журнал неизменяем', function () {
    $op = $this->service->purchase($this->store, [[$this->bread->id, 1]]);

    expect(fn () => $op->update(['note' => 'правка']))->toThrow(LogicException::class);
    expect(fn () => $op->delete())->toThrow(LogicException::class);
    expect(fn () => $op->items[0]->update(['quantity' => 99]))->toThrow(LogicException::class);
    expect(fn () => $op->items[0]->delete())->toThrow(LogicException::class);
});

it('инвариант: деньги и остатки сходятся с журналом после серии операций', function () {
    mt_srand(42);

    $products = Product::whereIn('name', ['Хлеб', 'Молоко', 'Яйца (десяток)', 'Сахар, 1 кг', 'Гречка, 1 кг'])->get();

    foreach ($products as $p) {
        $this->service->purchase($this->store, [[$p->id, 20]]);
    }

    for ($i = 0; $i < 20; $i++) {
        $product = $products[mt_rand(0, $products->count() - 1)];
        $qty = mt_rand(1, 12);

        try {
            match (mt_rand(0, 3)) {
                0 => $this->service->purchase($this->store, [[$product->id, $qty]], 'simulation'),
                1, 2 => $this->service->sale($this->store, [[$product->id, $qty]], 'simulation'),
                3 => $this->service->withdraw($this->store, mt_rand(1_000, 50_000)),
            };
        } catch (GameRuleException) {
            // отклонённые операции в журнал не попадают
        }
    }

    $store = $this->store->fresh();
    $game = $this->game->fresh();

    expect($store->cash)->toBe($game->starting_cash + (int) Operation::sum('cash_delta'))
        ->and($game->owner_wallet)->toBe((int) Operation::sum('owner_delta'))
        ->and(Operation::latest('id')->first()->cash_after)->toBe($store->cash)
        ->and(Operation::count())->toBeGreaterThan(5);

    foreach ($products as $p) {
        expect(stockOf($store, $p))->toBe((int) OperationItem::where('product_id', $p->id)->sum('stock_delta'));
    }
});

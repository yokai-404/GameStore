<?php

use App\Exceptions\InvalidOperationException;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\Game;
use App\Models\Operation;
use App\Models\Product;
use App\Models\Stock;
use App\Models\Store;
use App\Services\AutomationService;
use App\Services\OperationService;
use App\Services\ReconciliationService;
use App\Services\SimulationService;
use Database\Seeders\GameSeeder;

beforeEach(function () {
    $this->seed(GameSeeder::class);
    $this->ops = app(OperationService::class);
    $this->automation = app(AutomationService::class);
    $this->sim = app(SimulationService::class);
    $this->recon = app(ReconciliationService::class);
    $this->store = Store::first();
    $this->game = Game::first();
    $this->bread = Product::where('name', 'Хлеб')->first(); // закупка 25 ₽
    $this->cheese = Product::where('name', 'Сыр')->first(); // нет в ларьке
});

function breadStock(Store $store, Product $bread): int
{
    return Stock::where('store_id', $store->id)->where('product_id', $bread->id)->value('quantity');
}

it('автоматизация закрыта, пока игрок в ларьке', function () {
    expect(fn () => $this->automation->saveRule($this->game, $this->store, $this->bread->id, 10, 20))
        ->toThrow(InvalidOperationException::class, 'откроется');

    expect(AutomationRule::count())->toBe(0);
});

it('создаёт правило и обновляет его для той же пары магазин + товар', function () {
    $this->game->update(['stage' => 'shop']);
    $game = $this->game->fresh();

    $this->automation->saveRule($game, $this->store, $this->bread->id, 10, 20);
    $this->automation->saveRule($game, $this->store, $this->bread->id, 15, 40, false);

    $rule = AutomationRule::first();

    expect(AutomationRule::count())->toBe(1)
        ->and($rule->threshold)->toBe(15)
        ->and($rule->order_quantity)->toBe(40)
        ->and($rule->is_active)->toBeFalse();
});

it('не создаёт правило для товара, которого нет в магазине, и с неверными числами', function () {
    $this->game->update(['stage' => 'shop']);
    $game = $this->game->fresh();

    expect(fn () => $this->automation->saveRule($game, $this->store, $this->cheese->id, 10, 20))
        ->toThrow(InvalidOperationException::class, 'не продаётся');
    expect(fn () => $this->automation->saveRule($game, $this->store, $this->bread->id, -1, 20))
        ->toThrow(InvalidOperationException::class);
    expect(fn () => $this->automation->saveRule($game, $this->store, $this->bread->id, 10, 0))
        ->toThrow(InvalidOperationException::class);
});

it('правило срабатывает при низком остатке: заказ, журнал, изменение остатка и денег', function () {
    $this->game->update(['stage' => 'shop']);
    $this->ops->purchase($this->store, [[$this->bread->id, 3]]); // -75 ₽, остаток 3
    $this->automation->saveRule($this->game->fresh(), $this->store, $this->bread->id, 10, 20);

    $summary = $this->automation->runForGame($this->game->fresh(), null, true);

    expect($summary['checked'])->toBe(1)
        ->and($summary['ordered'])->toBe(1)
        ->and($summary['spent'])->toBe(50_000)
        ->and($summary['runs'])->toHaveCount(1);

    $run = AutomationRun::first();

    expect($run->status)->toBe('ordered')
        ->and($run->stock_before)->toBe(3)
        ->and($run->stock_after)->toBe(23)
        ->and($run->quantity_ordered)->toBe(20)
        ->and($run->cost)->toBe(50_000)
        ->and($run->cash_before)->toBe(992_500)
        ->and($run->cash_after)->toBe(942_500)
        ->and($run->message)->toContain('заказано 20')
        ->and($run->operation_id)->not->toBeNull();

    $op = Operation::find($run->operation_id);

    expect($op->type)->toBe('purchase')
        ->and($op->source)->toBe('auto')
        ->and(breadStock($this->store, $this->bread))->toBe(23)
        ->and($this->store->fresh()->cash)->toBe(942_500)
        ->and($this->recon->reconcile($this->game->fresh())['ok'])->toBeTrue();
});

it('если остатка достаточно, правило не срабатывает и ничего не пишет', function () {
    $this->game->update(['stage' => 'shop']);
    $this->ops->purchase($this->store, [[$this->bread->id, 10]]);
    $this->automation->saveRule($this->game->fresh(), $this->store, $this->bread->id, 10, 20); // 10 < 10 ложно

    $summary = $this->automation->runForGame($this->game->fresh());

    expect($summary['ordered'])->toBe(0)
        ->and(AutomationRun::count())->toBe(0)
        ->and(Operation::count())->toBe(1);
});

it('неактивное правило не срабатывает', function () {
    $this->game->update(['stage' => 'shop']);
    $this->automation->saveRule($this->game->fresh(), $this->store, $this->bread->id, 10, 20, false);

    $summary = $this->automation->runForGame($this->game->fresh());

    expect($summary['checked'])->toBe(0)->and(Operation::count())->toBe(0);
});

it('при нехватке денег заказ не делается, а причина пишется в журнал', function () {
    $this->game->update(['stage' => 'shop']);
    $this->ops->purchase($this->store, [[$this->bread->id, 3]]);
    $this->automation->saveRule($this->game->fresh(), $this->store, $this->bread->id, 10, 20);
    $this->store->update(['cash' => 10_000]); // 100 ₽, нужно 500 ₽

    $summary = $this->automation->runForGame($this->game->fresh());
    $run = AutomationRun::first();

    expect($summary['ordered'])->toBe(0)
        ->and($summary['skipped_funds'])->toBe(1)
        ->and($run->status)->toBe('skipped_funds')
        ->and($run->stock_before)->toBe(3)
        ->and($run->stock_after)->toBe(3)
        ->and($run->cost)->toBe(50_000)
        ->and($run->cash_before)->toBe(10_000)
        ->and($run->operation_id)->toBeNull()
        ->and($run->message)->toContain('не хватает')
        ->and(breadStock($this->store, $this->bread))->toBe(3)
        ->and(Operation::count())->toBe(1);
});

it('в симуляции правило срабатывает по дням, а итоги сходятся', function () {
    $this->game->update(['stage' => 'shop']);
    $this->ops->purchase($this->store, [[$this->bread->id, 10]]);
    $this->automation->saveRule($this->game->fresh(), $this->store, $this->bread->id, 15, 40);

    $s = $this->sim->simulate($this->game->fresh(), 5, 7);

    $ordered = AutomationRun::where('status', 'ordered')->count();

    expect($s['auto_orders'])->toBeGreaterThan(0)
        ->and($s['auto_orders'])->toBe($ordered)
        ->and(Operation::where('source', 'auto')->count())->toBe($ordered)
        ->and($s['auto_spent'])->toBe((int) AutomationRun::where('status', 'ordered')->sum('cost'));

    $recon = $this->recon->reconcile($this->game->fresh());

    expect(collect($recon['checks'])->where('ok', false)->pluck('key')->all())->toBe([])
        ->and($recon['ok'])->toBeTrue();
});

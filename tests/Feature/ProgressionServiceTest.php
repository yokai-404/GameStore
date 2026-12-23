<?php

use App\Exceptions\InvalidOperationException;
use App\Exceptions\StageRequirementException;
use App\Models\Game;
use App\Models\Operation;
use App\Models\Product;
use App\Models\Stock;
use App\Models\Store;
use App\Services\OperationService;
use App\Services\ProgressionService;
use App\Services\ReconciliationService;
use App\Services\ReportService;
use Database\Seeders\GameSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(GameSeeder::class);
    $this->ops = app(OperationService::class);
    $this->progression = app(ProgressionService::class);
    $this->recon = app(ReconciliationService::class);
    $this->reports = app(ReportService::class);
    $this->store = Store::first();
    $this->game = Game::first();
    $this->bread = Product::where('name', 'Хлеб')->first();
});

/** Лёгкие условия, чтобы пройти этапы в тесте без сотен операций. */
function easyStages(): void
{
    config([
        'game.stages.shop' => ['revenue' => 10_000, 'sales' => 2, 'cost' => 20_000],
        'game.stages.chain' => ['revenue' => 0, 'cost' => 30_000, 'initial_cash' => 50_000],
    ]);
}

function earnSomeRevenue($test): void
{
    $test->ops->purchase($test->store, [[$test->bread->id, 20]]);

    foreach (range(1, 3) as $_) {
        $test->ops->sale($test->store, [[$test->bread->id, 1]]); // 3 продажи по 40 ₽ = 120 ₽
    }
}

it('показывает условия перехода и прогресс', function () {
    $s = $this->progression->status($this->game);

    expect($s['stage'])->toBe('kiosk')
        ->and($s['stage_label'])->toBe('Ларёк')
        ->and($s['next']['target_stage'])->toBe('shop')
        ->and($s['next']['can_advance'])->toBeFalse()
        ->and(collect($s['next']['requirements'])->pluck('key')->all())->toBe(['revenue', 'sales', 'cash'])
        ->and($s['next']['requirements'][0]['met'])->toBeFalse()
        ->and($s['next']['unlocks'])->not->toBeEmpty()
        ->and($s['metrics']['revenue'])->toBe(0)
        ->and(collect($s['stages'])->pluck('reached')->all())->toBe([true, false, false]);
});

it('не даёт расшириться, пока условия не выполнены, и объясняет почему', function () {
    expect(fn () => $this->progression->upgradeToShop($this->game, $this->store))
        ->toThrow(StageRequirementException::class, 'выручка');

    expect($this->game->fresh()->stage)->toBe('kiosk')
        ->and(Operation::where('type', 'expansion')->count())->toBe(0);
});

it('Ларёк -> Магазин: списывает расход, открывает товары и меняет этап', function () {
    easyStages();
    earnSomeRevenue($this);

    expect($this->progression->status($this->game)['next']['can_advance'])->toBeTrue();

    $store = $this->progression->upgradeToShop($this->game, $this->store);

    expect($store->type)->toBe('shop')
        ->and($store->name)->toBe('Мой магазин')
        ->and($this->game->fresh()->stage)->toBe('shop')
        ->and(Stock::where('store_id', $store->id)->count())->toBe(10)
        ->and(Operation::where('type', 'expansion')->count())->toBe(1)
        ->and($this->reports->report($this->game)['expansion'])->toBe(20_000)
        ->and($this->recon->reconcile($this->game->fresh())['ok'])->toBeTrue();
});

it('нельзя расширяться дважды', function () {
    easyStages();
    earnSomeRevenue($this);
    $this->progression->upgradeToShop($this->game, $this->store);

    expect(fn () => $this->progression->upgradeToShop($this->game, $this->store))
        ->toThrow(InvalidOperationException::class);
});

it('Магазин -> Сеть: новая точка со своим складом и стартовыми деньгами, итоги сходятся', function () {
    easyStages();
    earnSomeRevenue($this);
    $store = $this->progression->upgradeToShop($this->game, $this->store);

    $new = $this->progression->openStore($this->game, $store, 'Точка на Лесной');

    expect(Store::count())->toBe(2)
        ->and($new->name)->toBe('Точка на Лесной')
        ->and($new->cash)->toBe(50_000)
        ->and($this->game->fresh()->stage)->toBe('chain')
        ->and(Stock::where('store_id', $new->id)->count())->toBe(10)
        ->and(Operation::where('type', 'transfer')->count())->toBe(2)
        // 1 000 000 - 50 000 (закупка) + 12 000 (продажи) - 20 000 - 30 000 - 50 000
        ->and($store->fresh()->cash)->toBe(862_000)
        ->and($this->reports->report($this->game)['expansion'])->toBe(50_000);

    expect($this->recon->reconcile($this->game->fresh())['ok'])->toBeTrue();

    $status = $this->progression->status($this->game->fresh());
    expect($status['stage'])->toBe('chain')
        ->and($status['metrics']['stores'])->toBe(2)
        ->and($status['next']['title'])->toBe('Открыть ещё одну точку');
});

it('открытие точки требует денег и ограничено максимумом точек', function () {
    easyStages();
    earnSomeRevenue($this);
    $store = $this->progression->upgradeToShop($this->game, $this->store);

    DB::table('stores')->where('id', $store->id)->update(['cash' => 10_000]);

    expect(fn () => $this->progression->openStore($this->game, $store->fresh()))
        ->toThrow(StageRequirementException::class);

    DB::table('stores')->where('id', $store->id)->update(['cash' => 5_000_000]);
    $this->progression->openStore($this->game, $store->fresh());

    config(['game.max_stores' => 2]);

    expect(fn () => $this->progression->openStore($this->game, $store->fresh()))
        ->toThrow(InvalidOperationException::class, 'максимум');
});

it('открыть точку из ларька нельзя', function () {
    expect(fn () => $this->progression->openStore($this->game, $this->store))
        ->toThrow(InvalidOperationException::class);
});

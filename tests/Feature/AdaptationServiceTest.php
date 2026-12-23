<?php

use App\Models\AdaptationLog;
use App\Models\AdaptationParam;
use App\Models\DailyStat;
use App\Models\Game;
use App\Models\Operation;
use App\Models\Product;
use App\Models\Store;
use App\Services\AdaptationService;
use App\Services\AutomationService;
use App\Services\OperationService;
use App\Services\ReconciliationService;
use App\Services\SimulationService;
use Database\Seeders\GameSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(GameSeeder::class);
    $this->ops = app(OperationService::class);
    $this->adaptation = app(AdaptationService::class);
    $this->sim = app(SimulationService::class);
    $this->recon = app(ReconciliationService::class);
    $this->store = Store::first();
    $this->game = Game::first();
    $this->bread = Product::where('name', 'Хлеб')->first();
    $this->milk = Product::where('name', 'Молоко')->first();
    $this->eggs = Product::where('name', 'Яйца (десяток)')->first();
});

function dayRow(int $storeId, int $productId, int $demand, int $sold, int $day = 1): array
{
    return [
        'store_id' => $storeId,
        'product_id' => $productId,
        'game_day' => $day,
        'demand' => $demand,
        'sold' => $sold,
        'lost' => $demand - $sold,
    ];
}

it('товар всегда в наличии: спрос растёт, товара нет: падает, середина: не меняется', function () {
    $s = $this->store->id;

    $changes = $this->adaptation->learn($this->game, 1, [
        dayRow($s, $this->bread->id, 20, 20), // 100 % -> цель 1,4 -> 1,000 + 0,080 = 1,080
        dayRow($s, $this->milk->id, 10, 0),   // 0 %   -> цель 0,6 -> 1,000 − 0,080 = 0,920
        dayRow($s, $this->eggs->id, 10, 5),   // 50 %  -> цель 1,0 -> без изменений
    ]);

    $m = $this->adaptation->multipliers($this->game);

    expect($changes)->toBe(2)
        ->and($m[$s][$this->bread->id])->toBe(1080)
        ->and($m[$s][$this->milk->id])->toBe(920)
        ->and($m[$s][$this->eggs->id])->toBe(1000)
        ->and(AdaptationParam::count())->toBe(3)
        ->and(AdaptationParam::where('product_id', $this->bread->id)->value('observations'))->toBe(1)
        ->and(AdaptationLog::count())->toBe(2);

    $log = AdaptationLog::where('product_id', $this->bread->id)->first();

    expect($log->kind)->toBe('update')
        ->and($log->old_permille)->toBe(1000)
        ->and($log->new_permille)->toBe(1080)
        ->and($log->demand)->toBe(20)
        ->and($log->sold)->toBe(20)
        ->and($log->fill_permille)->toBe(1000);
});

it('сдвиг накапливается день за днём', function () {
    $s = $this->store->id;

    $this->adaptation->learn($this->game, 1, [dayRow($s, $this->bread->id, 20, 20, 1)]);
    $this->adaptation->learn($this->game, 2, [dayRow($s, $this->bread->id, 20, 20, 2)]);

    // 1000 -> 1080 -> 1080 + (1400 − 1080) × 20 % = 1144
    expect($this->adaptation->multipliers($this->game)[$s][$this->bread->id])->toBe(1144)
        ->and(AdaptationParam::first()->observations)->toBe(2)
        ->and(AdaptationParam::first()->updated_day)->toBe(2);
});

it('день без спроса не даёт данных и ничего не меняет', function () {
    $changes = $this->adaptation->learn($this->game, 1, [dayRow($this->store->id, $this->bread->id, 0, 0)]);

    expect($changes)->toBe(0)->and(AdaptationParam::count())->toBe(0);
});

it('коэффициент не выходит за границы диапазона', function () {
    config(['game.adaptation.max_permille' => 1050]);

    $this->adaptation->learn($this->game, 1, [dayRow($this->store->id, $this->bread->id, 20, 20)]);

    expect($this->adaptation->multipliers($this->game)[$this->store->id][$this->bread->id])->toBe(1050);
});

it('статус показывает текущие значения, начальные значения и правило', function () {
    $this->adaptation->learn($this->game, 1, [dayRow($this->store->id, $this->bread->id, 20, 20)]);

    $status = $this->adaptation->status($this->game);
    $bread = collect($status['params'])->firstWhere('product_id', $this->bread->id);
    $milk = collect($status['params'])->firstWhere('product_id', $this->milk->id);

    expect($status['params'])->toHaveCount(5)
        ->and($status['initial_permille'])->toBe(1000)
        ->and($status['rule'])->toContain('доля обслуженного спроса')
        ->and($bread['multiplier_permille'])->toBe(1080)
        ->and($bread['multiplier'])->toBe('1,080')
        ->and($bread['changed'])->toBeTrue()
        ->and($milk['multiplier_permille'])->toBe(1000)
        ->and($milk['changed'])->toBeFalse();
});

it('сброс возвращает начальные значения и пишет запись в журнал', function () {
    $s = $this->store->id;
    $this->adaptation->learn($this->game, 1, [
        dayRow($s, $this->bread->id, 20, 20),
        dayRow($s, $this->milk->id, 10, 0),
        dayRow($s, $this->eggs->id, 10, 5),
    ]);

    $cleared = $this->adaptation->reset($this->game);

    expect($cleared)->toBe(3)
        ->and(AdaptationParam::count())->toBe(0)
        ->and($this->adaptation->multipliers($this->game))->toBe([])
        ->and(AdaptationLog::orderByDesc('id')->first()->kind)->toBe('reset');

    $status = $this->adaptation->status($this->game);
    expect(collect($status['params'])->every(fn ($p) => $p['multiplier_permille'] === 1000 && ! $p['changed']))->toBeTrue();
});

it('адаптация и её сброс не меняют проведённые операции и историю продаж', function () {
    $items = Product::where('unlock_stage', 'kiosk')->get()->map(fn ($p) => [$p->id, 20])->all();
    $this->ops->purchase($this->store, $items);
    $this->sim->simulate($this->game, 3, 11);

    $opsCount = Operation::count();
    $cashSum = (int) Operation::sum('cash_delta');
    $itemSum = (int) DB::table('operation_items')->sum('line_total');
    $sold = (int) DailyStat::sum('sold');

    expect(AdaptationParam::count())->toBeGreaterThan(0);

    $this->adaptation->reset($this->game->fresh());

    expect(Operation::count())->toBe($opsCount)
        ->and((int) Operation::sum('cash_delta'))->toBe($cashSum)
        ->and((int) DB::table('operation_items')->sum('line_total'))->toBe($itemSum)
        ->and((int) DailyStat::sum('sold'))->toBe($sold)
        ->and(AdaptationParam::count())->toBe(0)
        ->and($this->recon->reconcile($this->game->fresh())['ok'])->toBeTrue();
});

it('коэффициент меняет спрос в будущих днях', function () {
    $run = function (?int $permille) {
        DB::beginTransaction();

        try {
            $items = Product::where('unlock_stage', 'kiosk')->get()->map(fn ($p) => [$p->id, 20])->all();
            $this->ops->purchase(Store::first(), $items);

            if ($permille !== null) {
                AdaptationParam::create([
                    'game_id' => Game::first()->id,
                    'store_id' => Store::first()->id,
                    'product_id' => $this->bread->id,
                    'multiplier_permille' => $permille,
                    'observations' => 5,
                    'updated_day' => 0,
                ]);
            }

            $this->sim->simulate(Game::first(), 1, 77);

            return DailyStat::where('product_id', $this->bread->id)->where('game_day', 1)->value('demand');
        } finally {
            DB::rollBack();
        }
    };

    $base = $run(null);
    $boosted = $run(2000);
    $cut = $run(500);

    expect($boosted)->toBeGreaterThan($base)
        ->and($cut)->toBeLessThan($base);
});

it('наличие товара поддерживает спрос, отсутствие роняет: автоматизация меняет поведение системы', function () {
    $run = function (bool $withRule) {
        DB::beginTransaction();

        try {
            $game = Game::first();
            $store = Store::first();
            $game->update(['stage' => 'shop']);

            $this->ops->purchase($store, [[$this->bread->id, 20]]);

            if ($withRule) {
                app(AutomationService::class)->saveRule($game->fresh(), $store, $this->bread->id, 20, 60);
            }

            $this->sim->simulate($game->fresh(), 15, 9);

            return AdaptationParam::where('product_id', $this->bread->id)->value('multiplier_permille');
        } finally {
            DB::rollBack();
        }
    };

    $with = $run(true);
    $without = $run(false);

    expect($with)->toBeGreaterThan(1000)
        ->and($without)->toBeLessThan(1000)
        ->and($with)->toBeGreaterThan($without);
});

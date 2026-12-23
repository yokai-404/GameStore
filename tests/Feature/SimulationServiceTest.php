<?php

use App\Exceptions\InvalidOperationException;
use App\Models\DailyStat;
use App\Models\Game;
use App\Models\Operation;
use App\Models\Product;
use App\Models\Store;
use App\Services\OperationService;
use App\Services\ReconciliationService;
use App\Services\ReportService;
use App\Services\SimulationService;
use Database\Seeders\GameSeeder;
use Illuminate\Support\Facades\DB;
use App\Exceptions\GameRuleException;

beforeEach(function () {
    $this->seed(GameSeeder::class);
    $this->ops = app(OperationService::class);
    $this->sim = app(SimulationService::class);
    $this->recon = app(ReconciliationService::class);
    $this->reports = app(ReportService::class);
    $this->store = Store::first();
    $this->game = Game::first();
    $this->bread = Product::where('name', 'Хлеб')->first();
    $this->milk = Product::where('name', 'Молоко')->first();
});

function stockUp($test, int $each = 20): void
{
    $items = Product::where('unlock_stage', 'kiosk')->get()
        ->map(fn ($p) => [$p->id, $each])->all();

    $test->ops->purchase($test->store, $items);
}

it('симуляция продаёт, начисляет аренду, двигает дни и сохраняет статистику', function () {
    stockUp($this, 20);

    $s = $this->sim->simulate($this->game, 10, 42);

    $game = $this->game->fresh();

    expect($s['seed'])->toBe(42)
        ->and($s['days'])->toBe(10)
        ->and($s['from_day'])->toBe(1)
        ->and($s['to_day'])->toBe(10)
        ->and($game->current_day)->toBe(11)
        ->and($s['per_day'])->toHaveCount(10)
        ->and($s['sales'])->toBeGreaterThan(0)
        ->and($s['revenue'])->toBeGreaterThan(0)
        ->and(Operation::where('type', 'rent')->count())->toBe(10)
        ->and($s['rent_paid'])->toBe(10 * 30_000)
        ->and($s['rent_skipped_days'])->toBe(0);

    // каждый покупатель с покупкой = одна операция продажи
    expect(Operation::where('type', 'sale')->where('source', 'simulation')->count())->toBe($s['sales']);

    // отчёт по журналу совпадает с итогом симуляции
    expect($this->reports->report($game)['revenue'])->toBe($s['revenue']);

    // статистика: по строке на каждый день и товар, спрос = продано + упущено
    expect(DailyStat::count())->toBe(10 * 5);

    foreach (DailyStat::all() as $stat) {
        expect($stat->demand)->toBe($stat->sold + $stat->lost);
    }

    expect(DailyStat::sum('sold'))->toBe($s['units_sold'])
        ->and(DailyStat::sum('lost'))->toBe($s['units_lost']);

    // главное: итоги сходятся с журналом
    $recon = $this->recon->reconcile($game);
    expect(collect($recon['checks'])->where('ok', false)->pluck('key')->all())->toBe([])
        ->and($recon['ok'])->toBeTrue();
});

it('без товара на складе продаж нет, а спрос копится как упущенный', function () {
    $s = $this->sim->simulate($this->game, 3, 1);

    expect($s['sales'])->toBe(0)
        ->and($s['revenue'])->toBe(0)
        ->and($s['units_sold'])->toBe(0)
        ->and($s['units_lost'])->toBeGreaterThan(0)
        ->and(Operation::where('type', 'rent')->count())->toBe(3);

    expect($this->recon->reconcile($this->game->fresh())['ok'])->toBeTrue();
});

it('аренда не списывается, если денег не хватает', function () {
    $this->store->update(['cash' => 0]);

    $s = $this->sim->simulate($this->game, 2, 1);

    expect($s['rent_skipped_days'])->toBe(2)
        ->and($s['rent_paid'])->toBe(0)
        ->and(Operation::where('type', 'rent')->count())->toBe(0);
});

it('один и тот же seed даёт тот же результат, другой seed другой', function () {
    $run = function (int $seed) {
        DB::beginTransaction();

        try {
            $this->ops->purchase(Store::first(), [[$this->bread->id, 20], [$this->milk->id, 20]]);

            return $this->sim->simulate(Game::first(), 5, $seed);
        } finally {
            DB::rollBack();
        }
    };

    $a = $run(123);
    $b = $run(123);
    $c = $run(456);

    expect($a)->toEqual($b)
        ->and($a['per_day'])->not->toEqual($c['per_day']);
});

it('запрещает недопустимое число дней', function () {
    expect(fn () => $this->sim->simulate($this->game, 0))->toThrow(InvalidOperationException::class);
    expect(fn () => $this->sim->simulate($this->game, 366))->toThrow(InvalidOperationException::class);
});

it('большой поток: 60 дней с пополнением склада, итоги сходятся', function () {
    for ($round = 0; $round < 6; $round++) {
        // пополняем склад на то, что позволяют деньги: по каждому товару отдельно
        foreach (Product::where('unlock_stage', 'kiosk')->get() as $p) {
            try {
                $this->ops->purchase($this->store, [[$p->id, 30]]);
            } catch (GameRuleException) {
                // не хватило денег на этот товар: пропускаем
            }
        }

        $this->sim->simulate($this->game->fresh(), 10, 100 + $round);

        // забираем часть денег себе, чтобы проверить и вывод в потоке
        if ($this->store->fresh()->cash > 200_000) {
            $this->ops->withdraw($this->store, 100_000);
        }
    }

    $game = $this->game->fresh();
    $recon = $this->recon->reconcile($game);

    expect($game->current_day)->toBe(61)
        ->and(Operation::count())->toBeGreaterThan(300)
        ->and(collect($recon['checks'])->where('ok', false)->pluck('key')->all())->toBe([])
        ->and($recon['ok'])->toBeTrue();
});

<?php

namespace App\Services;

use App\Exceptions\InvalidOperationException;
use App\Models\Game;
use App\Models\Operation;
use App\Models\Product;
use App\Models\Stock;
use App\Models\Store;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Симулятор игровых дней. За каждый день:
 *  1. утром срабатывают правила автоматизации закупок;
 *  2. для каждого магазина считается дневной спрос: базовый × случайный коэффициент × адаптивный коэффициент;
 *  3. спрос раскладывается по покупателям (корзины по 1–3 единицы);
 *  4. каждый покупатель = отдельная операция продажи; чего нет на складе, то упущенный спрос;
 *  5. в конце дня списывается аренда, если хватает денег;
 *  6. результаты дня пишутся в daily_stats и по ним обновляется адаптация спроса.
 * Один и тот же seed на одинаковом состоянии даёт одинаковый результат.
 */
class SimulationService
{
    public function __construct(
        private readonly OperationService $operations,
        private readonly AutomationService $automation,
        private readonly AdaptationService $adaptation,
    ) {
    }

    public function simulate(Game $game, int $days, ?int $seed = null): array
    {
        $max = (int) config('game.simulation.max_days');

        if ($days < 1 || $days > $max) {
            throw new InvalidOperationException("Можно симулировать от 1 до {$max} дней.");
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $seed ??= random_int(1, 2_147_483_647);
        $rng = new Randomizer(new Mt19937($seed));
        $game = Game::query()->findOrFail($game->id);

        [$basketMin, $basketMax] = config('game.simulation.basket_size');
        $initialPermille = (int) config('game.adaptation.initial_permille');

        $fromDay = $game->current_day;
        $perDay = [];
        $totals = [
            'sales' => 0, 'revenue' => 0, 'units_sold' => 0, 'units_lost' => 0,
            'rent_paid' => 0, 'rent_skipped_days' => 0,
            'auto_orders' => 0, 'auto_skipped' => 0, 'auto_spent' => 0,
            'adaptation_updates' => 0,
        ];

        for ($i = 0; $i < $days; $i++) {
            $day = $game->current_day;
            $row = [
                'day' => $day, 'sales' => 0, 'revenue' => 0, 'units_sold' => 0, 'units_lost' => 0,
                'rent_paid' => 0, 'auto_orders' => 0, 'auto_spent' => 0,
            ];
            $statRows = [];

            // 1. автоматизация закупок (утром, до прихода покупателей)
            $auto = $this->automation->runForGame($game, $day);
            $row['auto_orders'] = $auto['ordered'];
            $row['auto_spent'] = $auto['spent'];
            $totals['auto_orders'] += $auto['ordered'];
            $totals['auto_skipped'] += $auto['skipped_funds'] + $auto['failed'];
            $totals['auto_spent'] += $auto['spent'];

            // коэффициенты адаптации на сегодня (обновлялись по итогам вчерашнего дня)
            $multipliers = $this->adaptation->multipliers($game);

            foreach ($game->stores()->orderBy('id')->get() as $store) {
                $stocks = Stock::query()->where('store_id', $store->id)->with('product')->orderBy('product_id')->get();

                $demand = [];
                $units = [];

                foreach ($stocks as $stock) {
                    $permille = $multipliers[$store->id][$stock->product_id] ?? $initialPermille;
                    $d = $this->demandFor($stock->product, $permille, $rng);
                    $demand[$stock->product_id] = $d;

                    for ($k = 0; $k < $d; $k++) {
                        $units[] = $stock->product_id;
                    }
                }

                $units = array_values($rng->shuffleArray($units));
                $baskets = $this->makeBaskets($units, $rng, $basketMin, $basketMax);

                $result = $this->operations->sellBatch($store, $baskets, Operation::SOURCE_SIMULATION);

                foreach ($demand as $productId => $d) {
                    $statRows[] = [
                        'game_id' => $game->id,
                        'store_id' => $store->id,
                        'product_id' => $productId,
                        'game_day' => $day,
                        'demand' => $d,
                        'sold' => $result['sold'][$productId] ?? 0,
                        'lost' => $result['lost'][$productId] ?? 0,
                    ];
                }

                $row['sales'] += $result['operations'];
                $row['revenue'] += $result['revenue'];
                $row['units_sold'] += array_sum($result['sold']);
                $row['units_lost'] += array_sum($result['lost']);

                // аренда в конце дня: если денег не хватает, день пропускается (долг не копится)
                $rent = (int) (config('game.rent_per_day')[$store->type] ?? 0);

                if ($rent > 0) {
                    $fresh = Store::query()->findOrFail($store->id);

                    if ($fresh->cash >= $rent) {
                        $this->operations->payRent($fresh, $rent, "Аренда за день {$day}", Operation::SOURCE_SIMULATION);
                        $row['rent_paid'] += $rent;
                    } else {
                        $totals['rent_skipped_days']++;
                    }
                }
            }

            foreach (array_chunk($statRows, 100) as $chunk) {
                DB::table('daily_stats')->upsert($chunk, ['store_id', 'product_id', 'game_day'], ['demand', 'sold', 'lost']);
            }

            // адаптация учится на итогах дня и влияет только на следующие дни
            $totals['adaptation_updates'] += $this->adaptation->learn($game, $day, $statRows);

            $game->update(['current_day' => $day + 1]);

            $row['cash'] = (int) Store::query()->where('game_id', $game->id)->sum('cash');
            $perDay[] = $row;

            foreach (['sales', 'revenue', 'units_sold', 'units_lost', 'rent_paid'] as $key) {
                $totals[$key] += $row[$key];
            }
        }

        return [
            'seed' => $seed,
            'days' => $days,
            'from_day' => $fromDay,
            'to_day' => $game->current_day - 1,
            'current_day' => $game->current_day,
            ...$totals,
            'formatted' => [
                'revenue' => Money::format($totals['revenue']),
                'rent_paid' => Money::format($totals['rent_paid']),
                'auto_spent' => Money::format($totals['auto_spent']),
            ],
            'per_day' => $perDay,
        ];
    }

    /** Дневной спрос на товар: базовый × шум (70–130 %) × адаптивный коэффициент (промилле). */
    private function demandFor(Product $product, int $permille, Randomizer $rng): int
    {
        [$lo, $hi] = config('game.simulation.demand_noise_percent');

        return max(0, (int) round($product->base_demand * $rng->getInt($lo, $hi) * $permille / 100_000));
    }

    /**
     * Раскладывает единицы спроса по покупателям.
     *
     * @param  array<int,int>  $units  список product_id, по одному на каждую единицу спроса
     * @return array<int, array<int,int>>  корзины [product_id => количество]
     */
    private function makeBaskets(array $units, Randomizer $rng, int $min, int $max): array
    {
        $baskets = [];
        $total = count($units);
        $i = 0;

        while ($i < $total) {
            $size = $rng->getInt($min, $max);
            $basket = [];

            foreach (array_slice($units, $i, $size) as $productId) {
                $basket[$productId] = ($basket[$productId] ?? 0) + 1;
            }

            $baskets[] = $basket;
            $i += $size;
        }

        return $baskets;
    }
}

<?php

namespace App\Services;

use App\Models\AdaptationLog;
use App\Models\AdaptationParam;
use App\Models\Game;
use App\Models\Stock;
use Illuminate\Support\Facades\DB;

/**
 * Адаптация спроса по накопленным данным о продажах.
 *
 * Сигнал: доля обслуженного спроса за день = продано ÷ спрос (по товару и магазину).
 *   цель      = target_low + (target_high − target_low) × доля
 *   новый коэф = старый + alpha × (цель − старый), в пределах [min, max]
 * Товар всегда в наличии: спрос растёт. Товара нет: спрос падает.
 * Коэффициент умножает дневной спрос ТОЛЬКО в будущих днях симуляции.
 * Проведённые операции и записи daily_stats не меняются никогда.
 * Все коэффициенты в промилле (1000 = ×1,000), без float.
 */
class AdaptationService
{
    /** Коэффициенты по магазинам и товарам: [store_id => [product_id => permille]]. */
    public function multipliers(Game $game): array
    {
        $out = [];

        foreach ($this->loadParams($game) as $storeId => $products) {
            foreach ($products as $productId => $p) {
                $out[$storeId][$productId] = $p['m'];
            }
        }

        return $out;
    }

    /**
     * Обновить коэффициенты по итогам дня.
     *
     * @param  array<int, array{store_id:int, product_id:int, demand:int, sold:int, lost:int}>  $statRows
     * @return int сколько коэффициентов изменилось (записей в журнале адаптации)
     */
    public function learn(Game $game, int $day, array $statRows): int
    {
        $cfg = config('game.adaptation');
        $current = $this->loadParams($game);

        $paramRows = [];
        $logRows = [];

        foreach ($statRows as $s) {
            if ($s['demand'] <= 0) {
                continue; // нет данных для вывода
            }

            $prev = $current[$s['store_id']][$s['product_id']] ?? ['m' => $cfg['initial_permille'], 'obs' => 0];
            $old = $prev['m'];

            $fill = intdiv($s['sold'] * 1000, $s['demand']);
            $target = $cfg['target_low_permille']
                + intdiv(($cfg['target_high_permille'] - $cfg['target_low_permille']) * $fill, 1000);
            $new = $old + intdiv(($target - $old) * $cfg['alpha_percent'], 100);
            $new = max($cfg['min_permille'], min($cfg['max_permille'], $new));

            $paramRows[] = [
                'game_id' => $game->id,
                'store_id' => $s['store_id'],
                'product_id' => $s['product_id'],
                'multiplier_permille' => $new,
                'observations' => $prev['obs'] + 1,
                'updated_day' => $day,
            ];

            if ($new !== $old) {
                $logRows[] = [
                    'game_id' => $game->id,
                    'store_id' => $s['store_id'],
                    'product_id' => $s['product_id'],
                    'game_day' => $day,
                    'kind' => AdaptationLog::KIND_UPDATE,
                    'old_permille' => $old,
                    'new_permille' => $new,
                    'demand' => $s['demand'],
                    'sold' => $s['sold'],
                    'lost' => $s['lost'],
                    'fill_permille' => $fill,
                    'note' => null,
                ];
            }
        }

        foreach (array_chunk($paramRows, 50) as $chunk) {
            DB::table('adaptation_params')->upsert(
                $chunk,
                ['store_id', 'product_id'],
                ['multiplier_permille', 'observations', 'updated_day'],
            );
        }

        foreach (array_chunk($logRows, 50) as $chunk) {
            DB::table('adaptation_logs')->insert($chunk);
        }

        return count($logRows);
    }

    /** Сброс: параметры возвращаются к начальным, история продаж и операции не трогаются. */
    public function reset(Game $game): int
    {
        return DB::transaction(function () use ($game) {
            $count = AdaptationParam::query()->where('game_id', $game->id)->count();

            AdaptationParam::query()->where('game_id', $game->id)->delete();

            $initial = self::format((int) config('game.adaptation.initial_permille'));

            AdaptationLog::create([
                'game_id' => $game->id,
                'game_day' => $game->current_day,
                'kind' => AdaptationLog::KIND_RESET,
                'note' => "Сброс адаптации: параметров возвращено к начальным ×{$initial}: {$count}. Проведённые операции не изменены.",
            ]);

            return $count;
        });
    }

    /** Текущие параметры, начальные значения, правила изменения. */
    public function status(Game $game): array
    {
        $cfg = config('game.adaptation');
        $params = $this->loadParams($game);
        $rows = [];

        foreach ($game->stores()->orderBy('id')->get() as $store) {
            $stocks = Stock::query()->where('store_id', $store->id)->with('product')->orderBy('product_id')->get();

            foreach ($stocks as $stock) {
                $p = $params[$store->id][$stock->product_id] ?? null;
                $m = $p['m'] ?? $cfg['initial_permille'];

                $rows[] = [
                    'store_id' => $store->id,
                    'store_name' => $store->name,
                    'product_id' => $stock->product_id,
                    'product_name' => $stock->product->name,
                    'emoji' => $stock->product->emoji,
                    'multiplier_permille' => $m,
                    'multiplier' => self::format($m),
                    'initial_permille' => $cfg['initial_permille'],
                    'observations' => $p['obs'] ?? 0,
                    'updated_day' => $p['day'] ?? null,
                    'changed' => $m !== $cfg['initial_permille'],
                ];
            }
        }

        return [
            'initial_permille' => $cfg['initial_permille'],
            'min_permille' => $cfg['min_permille'],
            'max_permille' => $cfg['max_permille'],
            'alpha_percent' => $cfg['alpha_percent'],
            'target_low_permille' => $cfg['target_low_permille'],
            'target_high_permille' => $cfg['target_high_permille'],
            'rule' => $this->describeRule($cfg),
            'changes_logged' => AdaptationLog::query()->where('game_id', $game->id)->count(),
            'params' => $rows,
        ];
    }

    /** 1080 -> «1,080» */
    public static function format(int $permille): string
    {
        return intdiv($permille, 1000).','.str_pad((string) ($permille % 1000), 3, '0', STR_PAD_LEFT);
    }

    private function describeRule(array $cfg): string
    {
        $low = self::format($cfg['target_low_permille']);
        $high = self::format($cfg['target_high_permille']);
        $min = self::format($cfg['min_permille']);
        $max = self::format($cfg['max_permille']);

        return "Раз в игровой день для каждого товара считается доля обслуженного спроса: продано ÷ спрос. "
            ."Цель = {$low} + ({$high} − {$low}) × доля. Коэффициент сдвигается к цели на {$cfg['alpha_percent']} % за день "
            ."и ограничен диапазоном {$min}–{$max}. Товар всегда в наличии: спрос растёт до ×{$high}. "
            ."Товара нет: спрос падает до ×{$low}. Коэффициент умножает спрос только в будущих днях.";
    }

    /** @return array<int, array<int, array{m:int, obs:int, day:int}>> */
    private function loadParams(Game $game): array
    {
        $out = [];

        $rows = AdaptationParam::query()->where('game_id', $game->id)->get();

        foreach ($rows as $row) {
            $out[$row->store_id][$row->product_id] = [
                'm' => $row->multiplier_permille,
                'obs' => $row->observations,
                'day' => $row->updated_day,
            ];
        }

        return $out;
    }
}

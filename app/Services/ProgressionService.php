<?php

namespace App\Services;

use App\Exceptions\InvalidOperationException;
use App\Exceptions\StageRequirementException;
use App\Models\Game;
use App\Models\Product;
use App\Models\Stock;
use App\Models\Store;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Развитие бизнеса: ларёк -> магазин -> сеть.
 * Условия и цены берутся из config/game.php. Показывает прогресс и выполняет переходы.
 */
class ProgressionService
{
    public const STAGES = ['kiosk' => 1, 'shop' => 2, 'chain' => 3];

    public const LABELS = ['kiosk' => 'Ларёк', 'shop' => 'Магазин', 'chain' => 'Сеть'];

    public function __construct(
        private readonly ReportService $reports,
        private readonly OperationService $operations,
    ) {
    }

    /** Текущий этап, накопленные показатели и условия следующего шага с прогрессом. */
    public function status(Game $game): array
    {
        $metrics = $this->metrics($game);
        $stores = $game->stores()->get();
        $bestCash = (int) ($stores->max('cash') ?? 0);

        return [
            'stage' => $game->stage,
            'stage_label' => self::LABELS[$game->stage] ?? $game->stage,
            'stages' => collect(self::STAGES)->map(fn (int $order, string $key) => [
                'key' => $key,
                'label' => self::LABELS[$key],
                'reached' => $order <= self::STAGES[$game->stage],
            ])->values()->all(),
            'metrics' => $metrics + ['stores' => $stores->count()],
            'metrics_formatted' => ['revenue' => Money::format($metrics['revenue'])],
            'next' => $this->buildNext($game, $metrics, $bestCash, $stores->count()),
        ];
    }

    /** Ларёк -> Магазин. Платит выбранный магазин. */
    public function upgradeToShop(Game $game, Store $store): Store
    {
        return DB::transaction(function () use ($game, $store) {
            $game = Game::query()->whereKey($game->id)->lockForUpdate()->firstOrFail();
            $store = Store::query()->whereKey($store->id)->lockForUpdate()->firstOrFail();

            if ($store->game_id !== $game->id) {
                throw new InvalidOperationException('Этот магазин относится к другой игре.');
            }

            if ($game->stage !== 'kiosk') {
                throw new InvalidOperationException('Ларёк уже вырос в магазин.');
            }

            $next = $this->buildNext($game, $this->metrics($game), $store->cash, $game->stores()->count());
            $this->assertRequirementsMet($next);

            $this->operations->expand($store, (int) config('game.stages.shop.cost'), 'Расширение: ларёк → магазин');

            $store->refresh();
            $store->update([
                'type' => 'shop',
                'name' => $store->name === 'Мой ларёк' ? 'Мой магазин' : $store->name,
            ]);

            $game->update(['stage' => 'shop']);
            $this->ensureStocks($store, 'shop');

            return $store->fresh();
        });
    }

    /** Открыть новую точку (этап «Сеть»). Платит выбранный магазин: стоимость открытия + стартовые деньги точке. */
    public function openStore(Game $game, Store $payer, ?string $name = null): Store
    {
        return DB::transaction(function () use ($game, $payer, $name) {
            $game = Game::query()->whereKey($game->id)->lockForUpdate()->firstOrFail();
            $payer = Store::query()->whereKey($payer->id)->lockForUpdate()->firstOrFail();

            if ($payer->game_id !== $game->id) {
                throw new InvalidOperationException('Этот магазин относится к другой игре.');
            }

            if (! in_array($game->stage, ['shop', 'chain'], true)) {
                throw new InvalidOperationException('Сначала нужно вырасти из ларька в магазин.');
            }

            $storeCount = $game->stores()->count();
            $max = (int) config('game.max_stores');

            if ($storeCount >= $max) {
                throw new InvalidOperationException("В сети уже максимум точек: {$max}.");
            }

            $next = $this->buildNext($game, $this->metrics($game), $payer->cash, $storeCount);
            $this->assertRequirementsMet($next);

            $cost = (int) config('game.stages.chain.cost');
            $initialCash = (int) config('game.stages.chain.initial_cash');
            $newName = ($name !== null && trim($name) !== '') ? trim($name) : 'Магазин №'.($storeCount + 1);

            $this->operations->expand($payer, $cost, "Открытие точки «{$newName}»");

            $new = Store::create([
                'game_id' => $game->id,
                'name' => $newName,
                'type' => 'shop',
                'cash' => 0,
                'opened_day' => $game->current_day,
            ]);

            $this->ensureStocks($new, 'chain');
            $this->operations->transfer($payer, $new, $initialCash, 'Стартовый капитал новой точки');

            $game->update(['stage' => 'chain']);

            return $new->fresh();
        });
    }

    /** @return array{revenue:int, sales_count:int} */
    private function metrics(Game $game): array
    {
        $totals = $this->reports->report($game);

        return [
            'revenue' => $totals['revenue'],
            'sales_count' => (int) ($totals['by_type']['sale'] ?? 0),
        ];
    }

    /** Условия следующего шага или null, если дальше расти некуда. */
    private function buildNext(Game $game, array $metrics, int $cash, int $storeCount): ?array
    {
        if ($game->stage === 'kiosk') {
            $c = config('game.stages.shop');
            $names = Product::query()->where('unlock_stage', 'shop')->orderBy('id')->pluck('name')->all();

            return $this->finalize([
                'target_stage' => 'shop',
                'title' => 'Открыть магазин',
                'description' => 'Ларёк вырастет в магазин: больше места, больше товаров и автоматизация закупок.',
                'cost' => $c['cost'],
                'requirements' => [
                    $this->req('revenue', 'Накопленная выручка', $metrics['revenue'], $c['revenue'], 'money'),
                    $this->req('sales', 'Проведено продаж', $metrics['sales_count'], $c['sales'], 'count'),
                    $this->req('cash', 'Деньги магазина на расширение', $cash, $c['cost'], 'money'),
                ],
                'unlocks' => array_values(array_filter([
                    $names ? 'Новые товары: '.implode(', ', $names) : null,
                    'Автоматизация закупок',
                    'Путь к сети: можно открыть вторую точку',
                ])),
            ]);
        }

        $max = (int) config('game.max_stores');

        if ($storeCount >= $max) {
            return null;
        }

        $c = config('game.stages.chain');
        $requirements = [];

        if ($game->stage === 'shop') {
            $requirements[] = $this->req('revenue', 'Накопленная выручка', $metrics['revenue'], $c['revenue'], 'money');
        }

        $requirements[] = $this->req(
            'cash',
            'Деньги магазина на открытие точки и её стартовый капитал',
            $cash,
            $c['cost'] + $c['initial_cash'],
            'money'
        );

        return $this->finalize([
            'target_stage' => 'chain',
            'title' => $game->stage === 'shop' ? 'Открыть вторую точку (сеть)' : 'Открыть ещё одну точку',
            'description' => 'Новая точка получает собственный склад, деньги и историю операций.',
            'cost' => $c['cost'] + $c['initial_cash'],
            'requirements' => $requirements,
            'unlocks' => [
                'Отдельный склад, деньги и журнал у каждой точки',
                'Переводы денег между точками',
                'Сводные отчёты по всей сети',
            ],
        ]);
    }

    private function req(string $key, string $title, int $current, int $target, string $unit): array
    {
        $fmt = fn (int $v) => $unit === 'money' ? Money::format($v) : (string) $v;

        return [
            'key' => $key,
            'title' => $title,
            'unit' => $unit,
            'current' => $current,
            'target' => $target,
            'current_formatted' => $fmt($current),
            'target_formatted' => $fmt($target),
            'met' => $current >= $target,
            'progress' => $target > 0 ? min(100, intdiv($current * 100, $target)) : 100,
        ];
    }

    private function finalize(array $next): array
    {
        $next['can_advance'] = collect($next['requirements'])->every(fn (array $r) => $r['met']);

        return $next;
    }

    private function assertRequirementsMet(?array $next): void
    {
        if ($next === null) {
            throw new InvalidOperationException('Дальше расти некуда.');
        }

        $unmet = array_values(array_filter($next['requirements'], fn (array $r) => ! $r['met']));

        if ($unmet !== []) {
            throw new StageRequirementException($unmet);
        }
    }

    /** Создаёт строки склада (остаток 0, базовые цены) для всех товаров, открытых на этом этапе. */
    private function ensureStocks(Store $store, string $stage): void
    {
        $existing = Stock::query()->where('store_id', $store->id)->pluck('product_id')->all();

        $stages = array_keys(array_filter(self::STAGES, fn (int $order) => $order <= self::STAGES[$stage]));

        Product::query()
            ->whereIn('unlock_stage', $stages)
            ->whereNotIn('id', $existing)
            ->orderBy('id')
            ->get()
            ->each(fn (Product $p) => Stock::create([
                'store_id' => $store->id,
                'product_id' => $p->id,
                'quantity' => 0,
                'purchase_price' => $p->base_purchase_price,
                'sale_price' => $p->base_sale_price,
            ]));
    }
}

<?php

namespace App\Services;

use App\Models\Game;
use App\Models\Operation;
use App\Models\Stock;
use App\Models\Store;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Сверка текущего состояния игры (деньги, остатки, кошелёк владельца) с журналом операций.
 * Ничего не меняет, только читает и сравнивает.
 */
class ReconciliationService
{
    public function __construct(private readonly ReportService $reports)
    {
    }

    public function reconcile(Game $game): array
    {
        /** @var Collection<int, Store> $stores */
        $stores = $game->stores()->orderBy('id')->get();
        $totals = $this->reports->report($game);

        $checks = [
            $this->cashIdentity($game, $stores, $totals),
            $this->storeCash($game, $stores),
            $this->ownerWallet($game, $totals),
            $this->stocks($game, $stores),
            $this->operationLines($game),
        ];

        return [
            'ok' => collect($checks)->every(fn (array $c) => $c['ok']),
            'game_day' => $game->current_day,
            'operations_count' => Operation::query()->where('game_id', $game->id)->count(),
            'checks' => $checks,
        ];
    }

    /** Деньги всех магазинов = старт + выручка − расходы − выводы. */
    private function cashIdentity(Game $game, Collection $stores, array $totals): array
    {
        $expected = $game->starting_cash + $totals['revenue'] - $totals['expenses'] - $totals['withdrawals'];
        $actual = (int) $stores->sum('cash');

        return $this->check(
            'cash_identity',
            'Деньги магазинов = стартовый капитал + выручка − расходы − выводы',
            $expected === $actual,
            $expected,
            $actual,
            'money',
            [
                'starting_cash' => $game->starting_cash,
                'revenue' => $totals['revenue'],
                'expenses' => $totals['expenses'],
                'withdrawals' => $totals['withdrawals'],
            ],
        );
    }

    /** Для каждого магазина: цепочка cash_after идёт без разрывов и приходит к текущим деньгам. */
    private function storeCash(Game $game, Collection $stores): array
    {
        $rows = [];
        $problems = 0;

        foreach ($stores as $index => $store) {
            // Первый магазин стартует со стартового капитала, остальные с нуля.
            $expectedInitial = $index === 0 ? $game->starting_cash : 0;
            $sumDelta = (int) Operation::query()->where('store_id', $store->id)->sum('cash_delta');
            $impliedInitial = $store->cash - $sumDelta;

            $prev = $expectedInitial;
            $badCount = 0;
            $firstBad = null;

            Operation::query()
                ->where('store_id', $store->id)
                ->select(['id', 'cash_delta', 'cash_after'])
                ->chunkById(500, function ($operations) use (&$prev, &$badCount, &$firstBad) {
                    foreach ($operations as $op) {
                        if ($prev + $op->cash_delta !== $op->cash_after) {
                            $badCount++;
                            $firstBad ??= $op->id;
                        }
                        $prev = $op->cash_after;
                    }
                });

            $ok = $impliedInitial === $expectedInitial && $badCount === 0 && $prev === $store->cash;
            $problems += $ok ? 0 : 1;

            $rows[] = [
                'store_id' => $store->id,
                'store_name' => $store->name,
                'ok' => $ok,
                'cash' => $store->cash,
                'last_cash_after' => $prev,
                'expected_initial_cash' => $expectedInitial,
                'implied_initial_cash' => $impliedInitial,
                'chain_errors' => $badCount,
                'first_bad_operation_id' => $firstBad,
            ];
        }

        return $this->check(
            'store_cash',
            'Деньги каждого магазина сходятся с цепочкой операций',
            $problems === 0,
            0,
            $problems,
            'count',
            $rows,
        );
    }

    /** Кошелёк владельца = сумма owner_delta = сумма выводов. */
    private function ownerWallet(Game $game, array $totals): array
    {
        $sumOwnerDelta = (int) Operation::query()->where('game_id', $game->id)->sum('owner_delta');
        $withdrawn = $totals['withdrawals'];
        $ok = $game->owner_wallet === $sumOwnerDelta && $game->owner_wallet === $withdrawn;

        return $this->check(
            'owner_wallet',
            'Деньги владельца = сумма выводов по журналу',
            $ok,
            $withdrawn,
            $game->owner_wallet,
            'money',
            ['sum_owner_delta' => $sumOwnerDelta, 'withdrawals' => $withdrawn],
        );
    }

    /** Остаток каждого товара = сумма stock_delta по журналу (начальный остаток 0). */
    private function stocks(Game $game, Collection $stores): array
    {
        $expected = [];

        $rows = DB::table('operation_items')
            ->join('operations', 'operations.id', '=', 'operation_items.operation_id')
            ->where('operations.game_id', $game->id)
            ->groupBy('operations.store_id', 'operation_items.product_id')
            ->selectRaw('operations.store_id as store_id, operation_items.product_id as product_id, SUM(operation_items.stock_delta) as total')
            ->get();

        foreach ($rows as $row) {
            $expected[$row->store_id.':'.$row->product_id] = (int) $row->total;
        }

        $mismatches = [];
        $seen = [];

        foreach (Stock::query()->whereIn('store_id', $stores->pluck('id'))->get() as $stock) {
            $key = $stock->store_id.':'.$stock->product_id;
            $seen[$key] = true;
            $exp = $expected[$key] ?? 0;

            if ($stock->quantity !== $exp) {
                $mismatches[] = [
                    'store_id' => $stock->store_id,
                    'product_id' => $stock->product_id,
                    'expected' => $exp,
                    'actual' => $stock->quantity,
                ];
            }
        }

        foreach ($expected as $key => $exp) {
            if (! isset($seen[$key]) && $exp !== 0) {
                [$storeId, $productId] = explode(':', $key);
                $mismatches[] = [
                    'store_id' => (int) $storeId,
                    'product_id' => (int) $productId,
                    'expected' => $exp,
                    'actual' => null,
                ];
            }
        }

        return $this->check(
            'stocks',
            'Остатки товаров = сумма движений по журналу',
            $mismatches === [],
            0,
            count($mismatches),
            'count',
            array_slice($mismatches, 0, 20),
        );
    }

    /** Внутри каждой операции: сумма позиций = изменение денег, строка = цена × количество. */
    private function operationLines(Game $game): array
    {
        $badSums = DB::table('operations')
            ->join('operation_items', 'operation_items.operation_id', '=', 'operations.id')
            ->where('operations.game_id', $game->id)
            ->whereIn('operations.type', [Operation::TYPE_PURCHASE, Operation::TYPE_SALE])
            ->groupBy('operations.id', 'operations.cash_delta')
            ->havingRaw('SUM(operation_items.line_total) <> ABS(operations.cash_delta)')
            ->pluck('operations.id')
            ->all();

        $withoutItems = Operation::query()
            ->where('game_id', $game->id)
            ->whereIn('type', [Operation::TYPE_PURCHASE, Operation::TYPE_SALE])
            ->whereDoesntHave('items')
            ->pluck('id')
            ->all();

        $badLines = DB::table('operation_items')
            ->join('operations', 'operations.id', '=', 'operation_items.operation_id')
            ->where('operations.game_id', $game->id)
            ->whereRaw('operation_items.line_total <> operation_items.unit_price * operation_items.quantity')
            ->pluck('operation_items.id')
            ->all();

        $count = count($badSums) + count($withoutItems) + count($badLines);

        return $this->check(
            'operation_lines',
            'Суммы позиций внутри операций сходятся',
            $count === 0,
            0,
            $count,
            'count',
            [
                'operations_with_wrong_total' => array_slice($badSums, 0, 20),
                'operations_without_items' => array_slice($withoutItems, 0, 20),
                'items_with_wrong_line_total' => array_slice($badLines, 0, 20),
            ],
        );
    }

    private function check(string $key, string $title, bool $ok, mixed $expected, mixed $actual, string $unit, array $details = []): array
    {
        return compact('key', 'title', 'ok', 'expected', 'actual', 'unit', 'details');
    }
}

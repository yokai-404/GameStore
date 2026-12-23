<?php

namespace App\Services;

use App\Exceptions\GameRuleException;
use App\Exceptions\InsufficientFundsException;
use App\Exceptions\InvalidOperationException;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\Game;
use App\Models\Operation;
use App\Models\Product;
use App\Models\Stock;
use App\Models\Store;
use App\Support\Money;

/**
 * Автоматизация закупок. Правило: «если остаток товара в магазине < порога, заказать N штук».
 * Заказ проводится обычной закупкой через OperationService (источник «auto»).
 * Если денег не хватает, заказ не делается, причина пишется в журнал срабатываний.
 * В журнал попадают только срабатывания (когда остаток ниже порога).
 */
class AutomationService
{
    public function __construct(private readonly OperationService $operations)
    {
    }

    public function saveRule(Game $game, Store $store, int $productId, int $threshold, int $orderQuantity, bool $active = true): AutomationRule
    {
        if (! in_array($game->stage, ['shop', 'chain'], true)) {
            throw new InvalidOperationException('Автоматизация закупок откроется после перехода из ларька в магазин.');
        }

        if ($store->game_id !== $game->id) {
            throw new InvalidOperationException('Этот магазин относится к другой игре.');
        }

        if ($threshold < 0) {
            throw new InvalidOperationException('Порог остатка не может быть отрицательным.');
        }

        if ($orderQuantity < 1) {
            throw new InvalidOperationException('Количество в заказе должно быть не меньше 1.');
        }

        $sold = Stock::query()->where('store_id', $store->id)->where('product_id', $productId)->exists();

        if (! $sold) {
            throw new InvalidOperationException('Этот товар не продаётся в выбранном магазине.');
        }

        return AutomationRule::query()->updateOrCreate(
            ['store_id' => $store->id, 'product_id' => $productId],
            [
                'game_id' => $game->id,
                'threshold' => $threshold,
                'order_quantity' => $orderQuantity,
                'is_active' => $active,
            ],
        );
    }

    /**
     * Проверить все активные правила игры и выполнить сработавшие.
     *
     * @return array{checked:int, ordered:int, skipped_funds:int, failed:int, spent:int, runs:array<int,AutomationRun>}
     */
    public function runForGame(Game $game, ?int $day = null, bool $withRuns = false): array
    {
        $day ??= $game->current_day;

        $summary = ['checked' => 0, 'ordered' => 0, 'skipped_funds' => 0, 'failed' => 0, 'spent' => 0, 'runs' => []];

        $rules = AutomationRule::query()
            ->where('game_id', $game->id)
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        foreach ($rules as $rule) {
            $summary['checked']++;

            $run = $this->runRule($rule, $day);

            if ($run === null) {
                continue;
            }

            if ($run->status === AutomationRun::STATUS_ORDERED) {
                $summary['ordered']++;
                $summary['spent'] += $run->cost;
            } elseif ($run->status === AutomationRun::STATUS_SKIPPED_FUNDS) {
                $summary['skipped_funds']++;
            } else {
                $summary['failed']++;
            }

            if ($withRuns) {
                $summary['runs'][] = $run;
            }
        }

        return $summary;
    }

    private function runRule(AutomationRule $rule, int $day): ?AutomationRun
    {
        $store = Store::query()->find($rule->store_id);
        $stock = Stock::query()->where('store_id', $rule->store_id)->where('product_id', $rule->product_id)->first();

        if (! $store || ! $stock || $stock->quantity >= $rule->threshold) {
            return null; // остатка достаточно: правило не сработало, ничего не пишем
        }

        $name = Product::query()->whereKey($rule->product_id)->value('name') ?? "товар №{$rule->product_id}";
        $qty = $rule->order_quantity;
        $before = $stock->quantity;
        $cashBefore = $store->cash;

        $base = [
            'game_id' => $rule->game_id,
            'rule_id' => $rule->id,
            'store_id' => $store->id,
            'product_id' => $rule->product_id,
            'game_day' => $day,
            'stock_before' => $before,
            'quantity_ordered' => 0,
            'cash_before' => $cashBefore,
        ];

        $head = "Остаток {$before} < порога {$rule->threshold}";

        try {
            $operation = $this->operations->purchase(
                $store,
                [[$rule->product_id, $qty]],
                Operation::SOURCE_AUTO,
                "Автозаказ по правилу №{$rule->id}",
            );

            $item = $operation->items->first();
            $cost = -$operation->cash_delta;

            return AutomationRun::create(array_merge($base, [
                'status' => AutomationRun::STATUS_ORDERED,
                'stock_after' => $item->stock_after,
                'quantity_ordered' => $qty,
                'cost' => $cost,
                'cash_after' => $operation->cash_after,
                'operation_id' => $operation->id,
                'message' => "{$head}: заказано {$qty} шт. «{$name}» на ".Money::format($cost)
                    .". Остаток {$before} → {$item->stock_after}, деньги "
                    .Money::format($cashBefore).' → '.Money::format($operation->cash_after).'.',
            ]));
        } catch (InsufficientFundsException $e) {
            return AutomationRun::create(array_merge($base, [
                'status' => AutomationRun::STATUS_SKIPPED_FUNDS,
                'stock_after' => $before,
                'cost' => $stock->purchase_price * $qty,
                'cash_after' => $cashBefore,
                'operation_id' => null,
                'message' => "{$head}, но заказ не сделан. ".$e->getMessage(),
            ]));
        } catch (GameRuleException $e) {
            return AutomationRun::create(array_merge($base, [
                'status' => AutomationRun::STATUS_FAILED,
                'stock_after' => $before,
                'cost' => 0,
                'cash_after' => $cashBefore,
                'operation_id' => null,
                'message' => "{$head}, но заказ не сделан. ".$e->getMessage(),
            ]));
        }
    }
}

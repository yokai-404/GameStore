<?php

namespace App\Services;

use App\Exceptions\InvalidOperationException;
use App\Models\Game;
use App\Models\Operation;
use App\Support\Money;

/**
 * Отчёт за период (в игровых днях, границы включительно). Считается только по журналу операций.
 *
 * Кассовая модель:
 *   расходы   = закупки + аренда + стоимость расширения
 *   результат = выручка − расходы
 * Вывод денег владельцу в расходы НЕ входит и показывается отдельно.
 */
class ReportService
{
    public function report(Game $game, ?int $fromDay = null, ?int $toDay = null, ?int $storeId = null): array
    {
        if ($fromDay !== null && $toDay !== null && $toDay < $fromDay) {
            throw new InvalidOperationException('Конец периода не может быть раньше его начала.');
        }

        $rows = Operation::query()
            ->where('game_id', $game->id)
            ->when($fromDay !== null, fn ($q) => $q->where('game_day', '>=', $fromDay))
            ->when($toDay !== null, fn ($q) => $q->where('game_day', '<=', $toDay))
            ->when($storeId !== null, fn ($q) => $q->where('store_id', $storeId))
            ->selectRaw('type, COUNT(*) as operations_count, SUM(cash_delta) as total')
            ->groupBy('type')
            ->get()
            ->keyBy('type');

        $total = fn (string $type): int => (int) ($rows->get($type)?->total ?? 0);

        $revenue = $total(Operation::TYPE_SALE);
        $purchases = -$total(Operation::TYPE_PURCHASE);
        $rent = -$total(Operation::TYPE_RENT);
        $expansion = -$total(Operation::TYPE_EXPANSION);
        $withdrawals = -$total(Operation::TYPE_WITHDRAWAL);

        $expenses = $purchases + $rent + $expansion;
        $result = $revenue - $expenses;

        $money = [
            'revenue' => $revenue,
            'purchases' => $purchases,
            'rent' => $rent,
            'expansion' => $expansion,
            'expenses' => $expenses,
            'result' => $result,
            'withdrawals' => $withdrawals,
        ];

        return [
            'period' => ['from_day' => $fromDay, 'to_day' => $toDay, 'store_id' => $storeId],
            ...$money,
            'operations_count' => (int) $rows->sum('operations_count'),
            'by_type' => $rows->map(fn ($r) => (int) $r->operations_count)->all(),
            'formatted' => array_map(fn (int $v) => Money::format($v), $money),
            'formulas' => [
                'expenses' => 'Расходы = закупки + аренда + стоимость расширения.',
                'result' => 'Результат периода = выручка − расходы. Вывод денег владельцу в расходы не входит.',
                'withdrawals' => 'Деньги, которые игрок забрал себе, показаны отдельно и не уменьшают результат.',
                'purchases' => 'Закупки считаются расходом в момент покупки (кассовый метод), поэтому нераспроданные остатки уменьшают результат периода.',
            ],
        ];
    }
}

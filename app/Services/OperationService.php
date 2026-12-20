<?php

namespace App\Services;

use App\Exceptions\InsufficientFundsException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\InvalidOperationException;
use App\Models\Game;
use App\Models\Operation;
use App\Models\Stock;
use App\Models\Store;
use Illuminate\Support\Facades\DB;

/**
 * Единственная точка, где меняются остатки и деньги.
 * Каждая операция: транзакция + блокировка строк + запись в журнал.
 */
class OperationService
{
    /** @param array<int, array{0:int,1:int}|array{product_id:int,quantity:int}> $items */
    public function purchase(Store $store, array $items, string $source = Operation::SOURCE_PLAYER, ?string $note = null): Operation
    {
        return $this->trade($store, $items, Operation::TYPE_PURCHASE, $source, $note);
    }

    /** @param array<int, array{0:int,1:int}|array{product_id:int,quantity:int}> $items */
    public function sale(Store $store, array $items, string $source = Operation::SOURCE_PLAYER, ?string $note = null): Operation
    {
        return $this->trade($store, $items, Operation::TYPE_SALE, $source, $note);
    }

    /** Игрок забирает часть денег себе. Это не расход магазина. */
    public function withdraw(Store $store, int $amount, ?string $note = null): Operation
    {
        $this->assertPositive($amount, 'Сумма вывода');

        return DB::transaction(function () use ($store, $amount, $note) {
            $locked = $this->lockStore($store);

            if ($locked->cash < $amount) {
                throw new InsufficientFundsException($amount, $locked->cash, 'вывода денег себе');
            }

            $game = Game::query()->whereKey($locked->game_id)->lockForUpdate()->firstOrFail();

            $locked->cash -= $amount;
            $locked->save();

            $game->owner_wallet += $amount;
            $game->save();

            $operation = Operation::create([
                'game_id' => $game->id,
                'store_id' => $locked->id,
                'type' => Operation::TYPE_WITHDRAWAL,
                'game_day' => $game->current_day,
                'cash_delta' => -$amount,
                'cash_after' => $locked->cash,
                'owner_delta' => $amount,
                'source' => Operation::SOURCE_PLAYER,
                'note' => $note,
            ]);

            $store->refresh();

            return $operation;
        });
    }

    /** Аренда: расход магазина без товаров. */
    public function payRent(Store $store, int $amount, ?string $note = null): Operation
    {
        $this->assertPositive($amount, 'Сумма аренды');

        return DB::transaction(function () use ($store, $amount, $note) {
            $locked = $this->lockStore($store);

            if ($locked->cash < $amount) {
                throw new InsufficientFundsException($amount, $locked->cash, 'оплаты аренды');
            }

            $game = Game::query()->findOrFail($locked->game_id);

            $locked->cash -= $amount;
            $locked->save();

            $operation = Operation::create([
                'game_id' => $game->id,
                'store_id' => $locked->id,
                'type' => Operation::TYPE_RENT,
                'game_day' => $game->current_day,
                'cash_delta' => -$amount,
                'cash_after' => $locked->cash,
                'owner_delta' => 0,
                'source' => Operation::SOURCE_PLAYER,
                'note' => $note,
            ]);

            $store->refresh();

            return $operation;
        });
    }

    private function trade(Store $store, array $items, string $type, string $source, ?string $note): Operation
    {
        if (! in_array($source, Operation::SOURCES, true)) {
            throw new InvalidOperationException('Неизвестный источник операции.');
        }

        $lines = $this->normalizeItems($items);
        $isSale = $type === Operation::TYPE_SALE;

        return DB::transaction(function () use ($store, $lines, $type, $source, $note, $isSale) {
            $locked = $this->lockStore($store);

            $stocks = Stock::query()
                ->where('store_id', $locked->id)
                ->whereIn('product_id', array_keys($lines))
                ->with('product')
                ->lockForUpdate()
                ->get()
                ->keyBy('product_id');

            $total = 0;
            $prepared = [];

            foreach ($lines as $productId => $quantity) {
                $stock = $stocks->get($productId);

                if (! $stock) {
                    throw new InvalidOperationException("Товар №{$productId} не продаётся в этом магазине.");
                }

                if ($isSale && $stock->quantity < $quantity) {
                    throw new InsufficientStockException($stock->product->name, $quantity, $stock->quantity);
                }

                $unitPrice = $isSale ? $stock->sale_price : $stock->purchase_price;
                $lineTotal = $unitPrice * $quantity;
                $total += $lineTotal;

                $prepared[] = [$stock, $quantity, $unitPrice, $lineTotal];
            }

            if (! $isSale && $locked->cash < $total) {
                throw new InsufficientFundsException($total, $locked->cash, 'закупки');
            }

            $cashDelta = $isSale ? $total : -$total;
            $locked->cash += $cashDelta;
            $locked->save();

            $operation = Operation::create([
                'game_id' => $locked->game_id,
                'store_id' => $locked->id,
                'type' => $type,
                'game_day' => Game::query()->whereKey($locked->game_id)->value('current_day'),
                'cash_delta' => $cashDelta,
                'cash_after' => $locked->cash,
                'owner_delta' => 0,
                'source' => $source,
                'note' => $note,
            ]);

            foreach ($prepared as [$stock, $quantity, $unitPrice, $lineTotal]) {
                $stockDelta = $isSale ? -$quantity : $quantity;
                $stock->quantity += $stockDelta;
                $stock->save();

                $operation->items()->create([
                    'product_id' => $stock->product_id,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'line_total' => $lineTotal,
                    'stock_delta' => $stockDelta,
                    'stock_after' => $stock->quantity,
                ]);
            }

            $store->refresh();

            return $operation->load('items.product');
        });
    }

    /**
     * Приводит позиции к виду [product_id => quantity], объединяет дубли.
     * Сортировка по id даёт одинаковый порядок блокировок.
     *
     * @return array<int,int>
     */
    private function normalizeItems(array $items): array
    {
        $lines = [];

        foreach ($items as $item) {
            $productId = $item['product_id'] ?? $item[0] ?? null;
            $quantity = $item['quantity'] ?? $item[1] ?? null;

            if (! is_int($productId) || ! is_int($quantity) || $quantity <= 0) {
                throw new InvalidOperationException('Количество товара должно быть целым числом больше нуля.');
            }

            $lines[$productId] = ($lines[$productId] ?? 0) + $quantity;
        }

        if ($lines === []) {
            throw new InvalidOperationException('Список товаров пуст.');
        }

        ksort($lines);

        return $lines;
    }

    private function assertPositive(int $amount, string $label): void
    {
        if ($amount <= 0) {
            throw new InvalidOperationException("{$label} должна быть больше нуля.");
        }
    }

    private function lockStore(Store $store): Store
    {
        return Store::query()->whereKey($store->id)->lockForUpdate()->firstOrFail();
    }
}

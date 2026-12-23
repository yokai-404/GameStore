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
    public function payRent(Store $store, int $amount, ?string $note = null, string $source = Operation::SOURCE_PLAYER): Operation
    {
        return $this->charge($store, $amount, Operation::TYPE_RENT, 'Сумма аренды', 'оплаты аренды', $note, $source);
    }

    /** Расширение: расход магазина без товаров (переход на новый этап, открытие точки). */
    public function expand(Store $store, int $cost, ?string $note = null): Operation
    {
        return $this->charge($store, $cost, Operation::TYPE_EXPANSION, 'Стоимость расширения', 'расширения', $note, Operation::SOURCE_PLAYER);
    }

    /**
     * Перевод денег между магазинами одной игры. Это не выручка и не расход:
     * в журнале две записи (списание и зачисление), в сумме по игре они дают ноль.
     *
     * @return array{out: Operation, in: Operation}
     */
    public function transfer(Store $from, Store $to, int $amount, ?string $note = null): array
    {
        $this->assertPositive($amount, 'Сумма перевода');

        if ($from->id === $to->id) {
            throw new InvalidOperationException('Нельзя переводить деньги в тот же магазин.');
        }

        if ($from->game_id !== $to->game_id) {
            throw new InvalidOperationException('Магазины относятся к разным играм.');
        }

        return DB::transaction(function () use ($from, $to, $amount, $note) {
            // блокируем оба магазина в порядке id, чтобы не было взаимных блокировок
            $stores = Store::query()
                ->whereIn('id', [$from->id, $to->id])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $src = $stores[$from->id];
            $dst = $stores[$to->id];

            if ($src->cash < $amount) {
                throw new InsufficientFundsException($amount, $src->cash, 'перевода');
            }

            $day = (int) Game::query()->whereKey($src->game_id)->value('current_day');
            $suffix = $note ? ': '.$note : '';

            $src->cash -= $amount;
            $src->save();
            $dst->cash += $amount;
            $dst->save();

            $out = Operation::create([
                'game_id' => $src->game_id,
                'store_id' => $src->id,
                'type' => Operation::TYPE_TRANSFER,
                'game_day' => $day,
                'cash_delta' => -$amount,
                'cash_after' => $src->cash,
                'owner_delta' => 0,
                'source' => Operation::SOURCE_PLAYER,
                'note' => 'Перевод в «'.$dst->name.'»'.$suffix,
            ]);

            $in = Operation::create([
                'game_id' => $dst->game_id,
                'store_id' => $dst->id,
                'type' => Operation::TYPE_TRANSFER,
                'game_day' => $day,
                'cash_delta' => $amount,
                'cash_after' => $dst->cash,
                'owner_delta' => 0,
                'source' => Operation::SOURCE_PLAYER,
                'note' => 'Перевод из «'.$src->name.'»'.$suffix,
            ]);

            $from->refresh();
            $to->refresh();

            return ['out' => $out, 'in' => $in];
        });
    }

    /**
     * Пакетная продажа для симуляции: каждая корзина = отдельная операция продажи.
     * Покупатель берёт то, что есть на складе; недостающее считается упущенным спросом.
     * Товар, которого нет, не продаётся никогда. Всё в одной транзакции, записи в журнал вставляются пачками.
     *
     * @param  array<int, array<int,int>>  $baskets  список корзин [product_id => желаемое количество]
     * @return array{operations:int, revenue:int, sold:array<int,int>, lost:array<int,int>}
     */
    public function sellBatch(Store $store, array $baskets, string $source = Operation::SOURCE_SIMULATION): array
    {
        if (! in_array($source, Operation::SOURCES, true)) {
            throw new InvalidOperationException('Неизвестный источник операции.');
        }

        return DB::transaction(function () use ($store, $baskets, $source) {
            $locked = $this->lockStore($store);
            $day = (int) Game::query()->whereKey($locked->game_id)->value('current_day');

            $stocks = Stock::query()->where('store_id', $locked->id)->lockForUpdate()->get()->keyBy('product_id');
            $qty = $stocks->map->quantity->all();

            $cash = $locked->cash;
            $operations = 0;
            $revenue = 0;
            $sold = [];
            $lost = [];
            $itemRows = [];
            $now = now();

            foreach ($baskets as $basket) {
                $lines = [];

                foreach ($basket as $productId => $wanted) {
                    $wanted = (int) $wanted;

                    if ($wanted <= 0) {
                        continue;
                    }

                    $take = min($wanted, $qty[$productId] ?? 0);

                    if ($take < $wanted) {
                        $lost[$productId] = ($lost[$productId] ?? 0) + ($wanted - $take);
                    }

                    if ($take > 0) {
                        $lines[$productId] = $take;
                    }
                }

                if ($lines === []) {
                    continue; // покупатель ушёл ни с чем, операции нет
                }

                $total = 0;
                foreach ($lines as $productId => $take) {
                    $total += $stocks[$productId]->sale_price * $take;
                }

                $cash += $total;

                $operationId = DB::table('operations')->insertGetId([
                    'game_id' => $locked->game_id,
                    'store_id' => $locked->id,
                    'type' => Operation::TYPE_SALE,
                    'game_day' => $day,
                    'cash_delta' => $total,
                    'cash_after' => $cash,
                    'owner_delta' => 0,
                    'source' => $source,
                    'note' => null,
                    'created_at' => $now,
                ]);

                foreach ($lines as $productId => $take) {
                    $qty[$productId] -= $take;
                    $price = $stocks[$productId]->sale_price;

                    $itemRows[] = [
                        'operation_id' => $operationId,
                        'product_id' => $productId,
                        'quantity' => $take,
                        'unit_price' => $price,
                        'line_total' => $price * $take,
                        'stock_delta' => -$take,
                        'stock_after' => $qty[$productId],
                    ];

                    $sold[$productId] = ($sold[$productId] ?? 0) + $take;
                }

                $operations++;
                $revenue += $total;

                if (count($itemRows) >= 100) {
                    DB::table('operation_items')->insert($itemRows);
                    $itemRows = [];
                }
            }

            if ($itemRows !== []) {
                DB::table('operation_items')->insert($itemRows);
            }

            foreach ($sold as $productId => $take) {
                Stock::query()->whereKey($stocks[$productId]->id)->update([
                    'quantity' => $qty[$productId],
                    'updated_at' => $now,
                ]);
            }

            $locked->cash = $cash;
            $locked->save();

            $store->refresh();

            return [
                'operations' => $operations,
                'revenue' => $revenue,
                'sold' => $sold,
                'lost' => $lost,
            ];
        });
    }

    /** Общий расход магазина без товаров (аренда, расширение). */
    private function charge(Store $store, int $amount, string $type, string $label, string $purpose, ?string $note, string $source): Operation
    {
        if (! in_array($source, Operation::SOURCES, true)) {
            throw new InvalidOperationException('Неизвестный источник операции.');
        }

        $this->assertPositive($amount, $label);

        return DB::transaction(function () use ($store, $amount, $type, $purpose, $note, $source) {
            $locked = $this->lockStore($store);

            if ($locked->cash < $amount) {
                throw new InsufficientFundsException($amount, $locked->cash, $purpose);
            }

            $game = Game::query()->findOrFail($locked->game_id);

            $locked->cash -= $amount;
            $locked->save();

            $operation = Operation::create([
                'game_id' => $game->id,
                'store_id' => $locked->id,
                'type' => $type,
                'game_day' => $game->current_day,
                'cash_delta' => -$amount,
                'cash_after' => $locked->cash,
                'owner_delta' => 0,
                'source' => $source,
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

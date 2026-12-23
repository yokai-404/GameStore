<?php

use App\Exceptions\GameRuleException;
use App\Models\Game;
use App\Models\Operation;
use App\Models\OperationItem;
use App\Models\Product;
use App\Models\Stock;
use App\Models\Store;
use App\Services\OperationService;
use App\Services\ReconciliationService;
use Database\Seeders\GameSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(GameSeeder::class);
    $this->ops = app(OperationService::class);
    $this->recon = app(ReconciliationService::class);
    $this->store = Store::first();
    $this->game = Game::first();
    $this->bread = Product::where('name', 'Хлеб')->first();
});

function failedKeys(array $result): array
{
    return collect($result['checks'])->where('ok', false)->pluck('key')->values()->all();
}

function makeSomeOperations($test): void
{
    $test->ops->purchase($test->store, [[$test->bread->id, 10]]);
    $test->ops->sale($test->store, [[$test->bread->id, 4]]);
    $test->ops->withdraw($test->store, 100_000);
}

it('на чистой игре сверка сходится', function () {
    $r = $this->recon->reconcile($this->game);

    expect($r['ok'])->toBeTrue()->and($r['checks'])->toHaveCount(5);
});

it('после обычных операций сверка сходится', function () {
    makeSomeOperations($this);

    $r = $this->recon->reconcile($this->game->fresh());

    expect($r['ok'])->toBeTrue()
        ->and($r['operations_count'])->toBe(3)
        ->and(failedKeys($r))->toBe([]);
});

it('после большого потока операций сверка сходится', function () {
    mt_srand(7);
    $products = Product::whereIn('name', ['Хлеб', 'Молоко', 'Яйца (десяток)', 'Сахар, 1 кг', 'Гречка, 1 кг'])->get();

    foreach ($products as $p) {
        $this->ops->purchase($this->store, [[$p->id, 20]]);
    }

    for ($i = 0; $i < 150; $i++) {
        $p = $products[mt_rand(0, $products->count() - 1)];
        $qty = mt_rand(1, 10);

        try {
            match (mt_rand(0, 4)) {
                0 => $this->ops->purchase($this->store, [[$p->id, $qty]], 'simulation'),
                1, 2, 3 => $this->ops->sale($this->store, [[$p->id, $qty]], 'simulation'),
                4 => $this->ops->withdraw($this->store, mt_rand(1_000, 20_000)),
            };
        } catch (GameRuleException) {
            // отклонённые операции в журнал не попадают
        }
    }

    $r = $this->recon->reconcile($this->game->fresh());

    expect(Operation::count())->toBeGreaterThan(100)
        ->and(failedKeys($r))->toBe([])
        ->and($r['ok'])->toBeTrue();
});

it('находит подмену денег магазина', function () {
    makeSomeOperations($this);
    DB::table('stores')->where('id', $this->store->id)->increment('cash', 100);

    $keys = failedKeys($this->recon->reconcile($this->game->fresh()));

    expect($keys)->toContain('cash_identity')->toContain('store_cash');
});

it('находит подмену остатка товара', function () {
    makeSomeOperations($this);
    DB::table('stocks')->where('store_id', $this->store->id)->where('product_id', $this->bread->id)->increment('quantity', 5);

    $r = $this->recon->reconcile($this->game->fresh());
    $stocks = collect($r['checks'])->firstWhere('key', 'stocks');

    expect(failedKeys($r))->toContain('stocks')
        ->and($stocks['details'][0])->toMatchArray(['expected' => 6, 'actual' => 11]);
});

it('находит подмену денег владельца', function () {
    makeSomeOperations($this);
    DB::table('games')->where('id', $this->game->id)->update(['owner_wallet' => 999]);

    expect(failedKeys($this->recon->reconcile($this->game->fresh())))->toContain('owner_wallet');
});

it('находит подмену суммы строки операции', function () {
    makeSomeOperations($this);
    $item = OperationItem::first();
    DB::table('operation_items')->where('id', $item->id)->update(['line_total' => 1]);

    expect(failedKeys($this->recon->reconcile($this->game->fresh())))->toContain('operation_lines');
});

it('находит разрыв в цепочке денег по журналу', function () {
    makeSomeOperations($this);
    $op = Operation::first();
    DB::table('operations')->where('id', $op->id)->update(['cash_after' => 1]);

    $r = $this->recon->reconcile($this->game->fresh());
    $storeCash = collect($r['checks'])->firstWhere('key', 'store_cash');

    expect(failedKeys($r))->toContain('store_cash')
        ->and($storeCash['details'][0]['first_bad_operation_id'])->toBe($op->id);
});

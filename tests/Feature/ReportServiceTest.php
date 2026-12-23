<?php

use App\Exceptions\InvalidOperationException;
use App\Models\Game;
use App\Models\Product;
use App\Models\Store;
use App\Services\OperationService;
use App\Services\ReportService;
use Database\Seeders\GameSeeder;

beforeEach(function () {
    $this->seed(GameSeeder::class);
    $this->ops = app(OperationService::class);
    $this->reports = app(ReportService::class);
    $this->store = Store::first();
    $this->game = Game::first();
    $this->bread = Product::where('name', 'Хлеб')->first(); // 25 ₽ / 40 ₽
});

it('считает выручку, расходы и результат; вывод отдельно и не в расходах', function () {
    $this->ops->purchase($this->store, [[$this->bread->id, 10]]); // -250 ₽
    $this->ops->sale($this->store, [[$this->bread->id, 4]]);      // +160 ₽
    $this->ops->payRent($this->store, 50_000);                    // -500 ₽
    $this->ops->withdraw($this->store, 300_000);                  // -3000 ₽ себе

    $r = $this->reports->report($this->game);

    expect($r['revenue'])->toBe(16_000)
        ->and($r['purchases'])->toBe(25_000)
        ->and($r['rent'])->toBe(50_000)
        ->and($r['expansion'])->toBe(0)
        ->and($r['expenses'])->toBe(75_000)
        ->and($r['result'])->toBe(-59_000)
        ->and($r['withdrawals'])->toBe(300_000)
        ->and($r['operations_count'])->toBe(4)
        ->and($r['by_type'])->toMatchArray(['purchase' => 1, 'sale' => 1, 'rent' => 1, 'withdrawal' => 1]);

    // вывод не повлиял на результат
    expect($r['result'])->toBe($r['revenue'] - $r['expenses']);
});

it('фильтрует отчёт по периоду игровых дней', function () {
    $this->ops->purchase($this->store, [[$this->bread->id, 10]]); // день 1

    $this->game->update(['current_day' => 2]);
    $this->ops->sale($this->store, [[$this->bread->id, 4]]);      // день 2

    $day1 = $this->reports->report($this->game, 1, 1);
    $day2 = $this->reports->report($this->game, 2, 2);
    $all = $this->reports->report($this->game, 1, 2);

    expect($day1['purchases'])->toBe(25_000)->and($day1['revenue'])->toBe(0)
        ->and($day2['revenue'])->toBe(16_000)->and($day2['purchases'])->toBe(0)
        ->and($all['result'])->toBe(16_000 - 25_000);
});

it('фильтрует отчёт по магазину', function () {
    $this->ops->purchase($this->store, [[$this->bread->id, 10]]);

    expect($this->reports->report($this->game, null, null, $this->store->id)['purchases'])->toBe(25_000)
        ->and($this->reports->report($this->game, null, null, 9999)['purchases'])->toBe(0);
});

it('пустой период даёт нули', function () {
    $r = $this->reports->report($this->game);

    expect($r['revenue'])->toBe(0)->and($r['expenses'])->toBe(0)->and($r['result'])->toBe(0)
        ->and($r['operations_count'])->toBe(0);
});

it('отклоняет период, где конец раньше начала', function () {
    expect(fn () => $this->reports->report($this->game, 5, 2))->toThrow(InvalidOperationException::class);
});

it('содержит форматированные суммы и объяснение формул', function () {
    $this->ops->purchase($this->store, [[$this->bread->id, 10]]);
    $r = $this->reports->report($this->game);

    expect(str_replace("\u{00A0}", ' ', $r['formatted']['purchases']))->toBe('250,00 ₽')
        ->and($r['formulas'])->toHaveKeys(['expenses', 'result', 'withdrawals', 'purchases']);
});

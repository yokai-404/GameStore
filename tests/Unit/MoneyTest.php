<?php

use App\Support\Money;

it('форматирует копейки без float', function () {
    $format = fn (int $k) => str_replace("\u{00A0}", ' ', Money::format($k));

    expect($format(123450))->toBe('1 234,50 ₽')
        ->and($format(5))->toBe('0,05 ₽')
        ->and($format(0))->toBe('0,00 ₽')
        ->and($format(-250000))->toBe('−2 500,00 ₽');
});

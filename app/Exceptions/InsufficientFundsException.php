<?php

namespace App\Exceptions;

use App\Support\Money;

class InsufficientFundsException extends GameRuleException
{
    public function __construct(
        public readonly int $needed,
        public readonly int $available,
        string $purpose = 'операции',
    ) {
        $short = $needed - $available;

        parent::__construct(
            'Недостаточно денег для '.$purpose.': нужно '.Money::format($needed)
            .', доступно '.Money::format($available)
            .', не хватает '.Money::format($short).'.'
        );
    }
}

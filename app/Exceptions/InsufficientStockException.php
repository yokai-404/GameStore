<?php

namespace App\Exceptions;

class InsufficientStockException extends GameRuleException
{
    public function __construct(
        public readonly string $productName,
        public readonly int $needed,
        public readonly int $available,
    ) {
        parent::__construct(
            "Недостаточно товара «{$productName}»: нужно {$needed} шт., на складе {$available} шт. Продажа отклонена."
        );
    }
}

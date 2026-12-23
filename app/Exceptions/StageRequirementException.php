<?php

namespace App\Exceptions;

use App\Support\Money;

/** Условия перехода на следующий этап не выполнены. Сообщение показывает, чего именно не хватает. */
class StageRequirementException extends GameRuleException
{
    /** @param array<int, array<string,mixed>> $unmet невыполненные требования */
    public function __construct(public readonly array $unmet)
    {
        $parts = array_map(function (array $r) {
            $current = $r['unit'] === 'money' ? Money::format($r['current']) : (string) $r['current'];
            $target = $r['unit'] === 'money' ? Money::format($r['target']) : (string) $r['target'];

            return "{$r['title']}: {$current} из {$target}";
        }, $unmet);

        parent::__construct('Условия перехода не выполнены. '.implode('; ', $parts).'.');
    }
}

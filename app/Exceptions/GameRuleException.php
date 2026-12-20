<?php

namespace App\Exceptions;

use RuntimeException;

/** Базовое исключение нарушения игровых правил. Сообщение можно показывать игроку. */
class GameRuleException extends RuntimeException
{
}

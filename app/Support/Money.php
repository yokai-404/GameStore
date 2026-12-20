<?php

namespace App\Support;

class Money
{
    /** Форматирует копейки: 123450 -> «1 234,50 ₽» (без float). */
    public static function format(int $kopecks): string
    {
        $sign = $kopecks < 0 ? '−' : '';
        $abs = abs($kopecks);
        $rub = intdiv($abs, 100);
        $kop = str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
        $nbsp = "\u{00A0}";

        return $sign.number_format($rub, 0, '', $nbsp).','.$kop.$nbsp.'₽';
    }
}

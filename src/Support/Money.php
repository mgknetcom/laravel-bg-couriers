<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Support;

final class Money
{
    public static function toCents(float|int|string|null $amount): int
    {
        if ($amount === null || $amount === '') {
            return 0;
        }

        return (int) round(((float) $amount) * 100);
    }

    public static function fromCents(int $cents): float
    {
        return round($cents / 100, 2);
    }

    /** Fixed two decimals as a string, for APIs that want "25.50". */
    public static function format(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}

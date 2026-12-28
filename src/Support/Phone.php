<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Support;

final class Phone
{
    /** Local Bulgarian numbers ("0888...") to "+359888...". Others only lose spaces. */
    public static function international(string $phone, string $countryPrefix = '359'): string
    {
        $clean = preg_replace('/[^\d+]/', '', $phone) ?? '';

        if (str_starts_with($clean, '+')) {
            return $clean;
        }

        if (str_starts_with($clean, '00')) {
            return '+'.substr($clean, 2);
        }

        if (str_starts_with($clean, '0')) {
            return '+'.$countryPrefix.substr($clean, 1);
        }

        if (str_starts_with($clean, $countryPrefix)) {
            return '+'.$clean;
        }

        return $clean;
    }

    /** Digits only, with a leading + kept when present. */
    public static function clean(string $phone): string
    {
        return preg_replace('/[^\d+]/', '', $phone) ?? '';
    }
}

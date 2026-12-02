<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/**
 * Prevod medzi eurami (API/UI) a centami (databáza) bez floatovej aritmetiky.
 */
final class Money
{
    private const PATTERN = '/^(\d{1,12})(?:\.(\d{1,2}))?$/';

    public static function tryToCents(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 && $value <= intdiv(PHP_INT_MAX, 100) ? $value * 100 : null;
        }

        if (is_float($value)) {
            // JSON číslo 24.5 → "24.50". Ak má viac ako 2 desatinné miesta, odmietneme ho.
            if (! is_finite($value) || round($value, 2) !== $value) {
                return null;
            }
            $value = number_format($value, 2, '.', '');
        }

        if (! is_string($value) || ! preg_match(self::PATTERN, trim($value), $m)) {
            return null;
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
    }

    public static function toCents(mixed $value): int
    {
        return self::tryToCents($value)
            ?? throw new InvalidArgumentException('Invalid money amount.');
    }

    /** 2450 → "24.50" (string, aby JSON klienti nedostali float). */
    public static function format(int $cents): string
    {
        return sprintf('%s%d.%02d', $cents < 0 ? '-' : '', intdiv(abs($cents), 100), abs($cents) % 100);
    }

    /** 2450 → "24,50 €" (slovenský formát pre zákazníka). */
    public static function formatSk(int $cents): string
    {
        $whole = number_format(intdiv(abs($cents), 100), 0, ',', "\u{00A0}");

        return sprintf("%s%s,%02d\u{00A0}€", $cents < 0 ? '-' : '', $whole, abs($cents) % 100);
    }
}

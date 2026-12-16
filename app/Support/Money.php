<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Money is DECIMAL(12,2) in the database and whole cents (int) in PHP
 * arithmetic, so no float rounding touches a balance.
 */
final class Money
{
    /** Parses "12,500", "12500.5" or 12500 into cents; null when not a valid amount. */
    public static function toCents(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value * 100;
        }
        $string = str_replace([',', ' ', 'KES', 'Ksh', 'KSh'], '', trim((string) $value));
        if (preg_match('/^(-)?(\d{1,10})(?:\.(\d{1,2}))?$/', $string, $m) !== 1) {
            return null;
        }
        $cents = ((int) $m[2]) * 100 + (int) str_pad($m[3] ?? '0', 2, '0');
        return $m[1] === '-' ? -$cents : $cents;
    }

    /** Cents to the DECIMAL string the database stores. */
    public static function toDecimal(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $cents = abs($cents);
        return sprintf('%s%d.%02d', $sign, intdiv($cents, 100), $cents % 100);
    }

    /** KES 12,500 with no decimals unless the amount has cents. */
    public static function format(mixed $amount, string $currency = 'KES'): string
    {
        $cents = self::toCents($amount ?? 0) ?? 0;
        $negative = $cents < 0;
        $cents = abs($cents);
        $whole = number_format(intdiv($cents, 100));
        $text = $cents % 100 === 0 ? $whole : $whole . '.' . sprintf('%02d', $cents % 100);
        return ($negative ? '-' : '') . trim($currency . ' ' . $text);
    }
}

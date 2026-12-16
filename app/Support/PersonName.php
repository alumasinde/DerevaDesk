<?php

declare(strict_types=1);

namespace App\Support;

/** The one place full names are built, so screens, receipts and SMS agree. */
final class PersonName
{
    public static function full(?string $first, ?string $middle, ?string $last): string
    {
        return implode(' ', array_filter([trim((string) $first), trim((string) $middle), trim((string) $last)], static fn (string $p): bool => $p !== ''));
    }

    public static function short(?string $first, ?string $last): string
    {
        return self::full($first, null, $last);
    }

    /** @param array<string, mixed>|null $row */
    public static function fromRow(?array $row, string $prefix = ''): string
    {
        if ($row === null) {
            return '';
        }
        return self::full($row[$prefix . 'first_name'] ?? null, $row[$prefix . 'middle_name'] ?? null, $row[$prefix . 'last_name'] ?? null);
    }

    /** @param array<string, mixed>|null $row */
    public static function shortFromRow(?array $row, string $prefix = ''): string
    {
        if ($row === null) {
            return '';
        }
        return self::short($row[$prefix . 'first_name'] ?? null, $row[$prefix . 'last_name'] ?? null);
    }
}

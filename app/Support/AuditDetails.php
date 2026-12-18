<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Turns an audit row's JSON details into text a person can read, like
 * "Phone: 0712000001 → 0712000002 · Learner: #42". Field pairs are joined
 * with a middle dot, changed values show "old → new", lists show "a, b".
 */
final class AuditDetails
{
    /** Keys whose array values are lists of things, never before/after pairs. */
    private const LISTS = [
        'added' => true, 'removed' => true, 'classes' => true,
        'clashes' => true, 'secrets_changed' => true,
    ];

    /** Whole words that keep their capitals when a snake_case key becomes a label. */
    private const ACRONYMS = [
        'mpesa' => 'M-Pesa', 'sms' => 'SMS', 'stk' => 'STK', 'ntsa' => 'NTSA',
        'url' => 'URL', 'urls' => 'URLs', 'pdl' => 'PDL',
    ];

    public static function format(?string $json, string $timezone): string
    {
        if ($json === null || $json === '') {
            return '';
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return $json;
        }
        $parts = [];
        foreach ($data as $key => $value) {
            $part = self::pair((string) $key, $value, $timezone);
            if ($part !== null) {
                $parts[] = $part;
            }
        }
        return implode(' · ', $parts);
    }

    /** One "Label: value" line, or null when the value adds nothing. */
    private static function pair(string $key, mixed $value, string $timezone): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        [$label, $isId] = self::label($key);
        if (is_bool($value)) {
            return $label . ': ' . ($value ? 'yes' : 'no');
        }
        if (is_scalar($value)) {
            return $label . ': ' . self::text($value, $timezone, $isId, self::boolish($key));
        }
        if ($key === 'lesson_plan' && is_array($value)) {
            $lessons = 0;
            foreach ($value as $row) {
                $lessons += is_array($row) ? (int) ($row['count'] ?? 0) : 0;
            }
            return $label . ': ' . count($value) . ' types, ' . $lessons . ' lessons';
        }
        if (self::isChange($key, $value)) {
            [$old, $new] = array_values($value);
            return $label . ': ' . self::side($old, $timezone, $isId, self::boolish($key)) . ' → ' . self::side($new, $timezone, $isId, self::boolish($key));
        }
        if (array_is_list($value)) {
            return $label . ': ' . implode(', ', array_map(static fn ($v): string => self::item($v), $value));
        }
        $inner = [];
        foreach ($value as $k => $v) {
            $inner[] = self::label((string) $k)[0] . ' ' . self::item($v);
        }
        return $label . ': ' . implode(', ', $inner);
    }

    /** A stored "changed" array: [old, new] or {from: old, to: new}. */
    private static function isChange(string $key, array $value): bool
    {
        if (array_keys($value) === ['from', 'to']) {
            return true;
        }
        if (isset(self::LISTS[$key]) || !array_is_list($value) || count($value) !== 2) {
            return false;
        }
        return (is_scalar($value[0]) || $value[0] === null) && (is_scalar($value[1]) || $value[1] === null);
    }

    /** @return array{0: string, 1: bool} the label and whether the value is an id shown as "#N" */
    private static function label(string $key): array
    {
        $isId = str_ends_with($key, '_id');
        $base = $isId ? substr($key, 0, -3) : $key;
        $words = array_map(static fn (string $w): string => self::ACRONYMS[$w] ?? $w, explode('_', $base));
        return [ucfirst(implode(' ', $words)), $isId];
    }

    /** Keys like is_active or has_passkey read better as yes/no than 1/0. */
    private static function boolish(string $key): bool
    {
        return str_starts_with($key, 'is_') || str_starts_with($key, 'has_');
    }

    /** One side of a changed value; empty reads as "blank". */
    private static function side(mixed $value, string $timezone, bool $isId, bool $boolish): string
    {
        if ($value === null || $value === '') {
            return 'blank';
        }
        if (is_array($value)) {
            return implode(', ', array_map(static fn ($v): string => self::item($v), $value));
        }
        return self::text($value, $timezone, $isId, $boolish);
    }

    /** A single scalar: ids as "#N", datetimes to local time, flags as yes/no. */
    private static function text(mixed $value, string $timezone, bool $isId, bool $boolish): string
    {
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }
        if ($boolish && ($value === 0 || $value === 1 || $value === '0' || $value === '1')) {
            return (string) $value === '1' ? 'yes' : 'no';
        }
        $text = (string) $value;
        if ($isId && ctype_digit($text)) {
            return '#' . $text;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) === 1) {
            return (new DateTimeImmutable($text))->format('j M Y');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $text) === 1) {
            return (new DateTimeImmutable($text, new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone($timezone))
                ->format('j M Y, H:i');
        }
        return preg_match('/^[a-z0-9_]+$/', $text) === 1 ? str_replace('_', ' ', $text) : $text;
    }

    /** One element of a list value; nested arrays fall back to JSON. */
    private static function item(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }
        if (is_scalar($value)) {
            $text = (string) $value;
            return preg_match('/^[a-z0-9_]+$/', $text) === 1 ? str_replace('_', ' ', $text) : $text;
        }
        return (string) json_encode($value);
    }
}

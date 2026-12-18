<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Turns an audit row's JSON details into rows a person can read in a small
 * table: each entry is a label plus a value, or a label plus the value it
 * had before and the one it has now ("was" / "now" columns in the view).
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
        'url' => 'URL', 'urls' => 'URLs', 'pdl' => 'PDL', 'c2b' => 'C2B',
    ];

    /**
     * @return list<array{label: string, was: string|null, now: string}>
     *         was is null for a plain value, set for a changed field.
     */
    public static function rows(?string $json, string $timezone): array
    {
        if ($json === null || $json === '') {
            return [];
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return [['label' => 'Details', 'was' => null, 'now' => $json]];
        }
        $rows = [];
        foreach ($data as $key => $value) {
            $row = self::row((string) $key, $value, $timezone);
            if ($row !== null) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    /** @return array{label: string, was: string|null, now: string}|null */
    private static function row(string $key, mixed $value, string $timezone): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }
        $label = self::label($key);
        if (is_bool($value)) {
            return ['label' => $label, 'was' => null, 'now' => $value ? 'yes' : 'no'];
        }
        if (is_scalar($value)) {
            return ['label' => $label, 'was' => null, 'now' => self::text($value, $timezone, self::boolish($key))];
        }
        if ($key === 'lesson_plan' && is_array($value)) {
            $lessons = 0;
            foreach ($value as $row) {
                $lessons += is_array($row) ? (int) ($row['count'] ?? 0) : 0;
            }
            return ['label' => $label, 'was' => null, 'now' => count($value) . ' types, ' . $lessons . ' lessons'];
        }
        if (self::isChange($key, $value)) {
            [$old, $new] = array_values($value);
            return [
                'label' => $label,
                'was' => self::side($old, $timezone, self::boolish($key)),
                'now' => self::side($new, $timezone, self::boolish($key)),
            ];
        }
        if (array_is_list($value)) {
            return ['label' => $label, 'was' => null, 'now' => implode(', ', array_map(static fn ($v): string => self::item($v), $value))];
        }
        $inner = [];
        foreach ($value as $k => $v) {
            $inner[] = self::label((string) $k) . ' ' . self::item($v);
        }
        return ['label' => $label, 'was' => null, 'now' => implode(', ', $inner)];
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

    /** "learner_no" -> "Learner no", "learner_id" -> "Learner". */
    private static function label(string $key): string
    {
        $base = str_ends_with($key, '_id') ? substr($key, 0, -3) : $key;
        $words = array_map(static fn (string $w): string => self::ACRONYMS[$w] ?? $w, explode('_', $base));
        return ucfirst(implode(' ', $words));
    }

    /** Keys like is_active or has_passkey read better as yes/no than 1/0. */
    private static function boolish(string $key): bool
    {
        return str_starts_with($key, 'is_') || str_starts_with($key, 'has_');
    }

    /** One side of a changed value; empty reads as "blank". */
    private static function side(mixed $value, string $timezone, bool $boolish): string
    {
        if ($value === null || $value === '') {
            return 'blank';
        }
        if (is_array($value)) {
            return implode(', ', array_map(static fn ($v): string => self::item($v), $value));
        }
        return self::text($value, $timezone, $boolish);
    }

    /** A single scalar: datetimes to local time, flags as yes/no. */
    private static function text(mixed $value, string $timezone, bool $boolish): string
    {
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }
        if ($boolish && ($value === 0 || $value === 1 || $value === '0' || $value === '1')) {
            return (string) $value === '1' ? 'yes' : 'no';
        }
        $text = (string) $value;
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

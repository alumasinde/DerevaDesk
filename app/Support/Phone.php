<?php

declare(strict_types=1);

namespace App\Support;

/** Kenyan mobile numbers: stored as 2547XXXXXXXX or 2541XXXXXXXX, shown as 0712 345 678. */
final class Phone
{
    public static function normalise(string $input): ?string
    {
        $digits = preg_replace('/\D+/', '', $input) ?? '';
        if (preg_match('/^(?:254|0)?([71]\d{8})$/', $digits, $m) === 1) {
            return '254' . $m[1];
        }
        return null;
    }

    /**
     * Turns a typed search into the stored form, so "0712 345" finds 254712345678.
     * Anything that is not a phone number fragment comes back unchanged.
     */
    public static function searchTerm(string $search): string
    {
        $compact = preg_replace('/[\s\-()]+/', '', trim($search)) ?? '';
        if (preg_match('/^(?:\+?254|0)([71]\d{0,8})$/', $compact, $m) === 1) {
            return '254' . $m[1];
        }
        return $search;
    }

    public static function format(?string $stored): string
    {
        if ($stored === null || $stored === '') {
            return '';
        }
        if (preg_match('/^254(\d{3})(\d{3})(\d{3})$/', $stored, $m) === 1) {
            return "0{$m[1]} {$m[2]} {$m[3]}";
        }
        return $stored;
    }
}

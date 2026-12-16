<?php

declare(strict_types=1);

namespace App\Support;

/** Number plates, shown upper case with one space: "kda123a" becomes "KDA 123A". */
final class Plate
{
    /** Normalised plate, or null when it doesn't look like a plate. */
    public static function normalise(string $plate): ?string
    {
        $compact = strtoupper((string) preg_replace('/[\s-]+/', '', $plate));
        if ($compact === '' || strlen($compact) > 12 || !preg_match('/^[A-Z0-9]+$/', $compact)) {
            return null;
        }
        if (preg_match('/^([A-Z]+)(\d+[A-Z]*)$/', $compact, $m)) {
            return $m[1] . ' ' . $m[2];
        }
        return $compact;
    }
}

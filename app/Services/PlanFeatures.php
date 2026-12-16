<?php

declare(strict_types=1);

namespace App\Services;

/**
 * What a school's plan switches on. Permissions for a feature the plan leaves out are
 * dropped from every user of that school, so menus, routes and services all follow the
 * plan without checking it themselves. The school row carries the plan flags
 * (SchoolRepository joins them); a school with no plan gets everything.
 */
final class PlanFeatures
{
    /** Plan flag => [label, permission codes or prefixes ending in '.'] */
    public const GATED = [
        'has_compliance' => ['compliance alerts', ['compliance.']],
        'has_reports' => ['reports', ['reports.']],
        'has_owner_dashboard' => ['the owner dashboard across branches', ['dashboard.view_all_branches']],
    ];

    /** @param array<string, mixed> $school */
    public static function has(array $school, string $flag): bool
    {
        return !array_key_exists($flag, $school) || $school[$flag] === null || (int) $school[$flag] === 1;
    }

    /**
     * Drops the permissions of features the plan leaves out.
     *
     * @param array<string, list<int>|null> $permissions
     * @param array<string, mixed> $school
     * @return array<string, list<int>|null>
     */
    public static function filter(array $permissions, array $school): array
    {
        foreach (array_keys($permissions) as $code) {
            if (self::blockedFeature($code, $school) !== null) {
                unset($permissions[$code]);
            }
        }
        return $permissions;
    }

    /**
     * The feature label when the plan leaves this permission out, else null.
     *
     * @param array<string, mixed> $school
     */
    public static function blockedFeature(string $code, array $school): ?string
    {
        foreach (self::GATED as $flag => [$label, $patterns]) {
            if (self::has($school, $flag)) {
                continue;
            }
            foreach ($patterns as $pattern) {
                if ($code === $pattern || (str_ends_with($pattern, '.') && str_starts_with($code, $pattern))) {
                    return $label;
                }
            }
        }
        return null;
    }
}

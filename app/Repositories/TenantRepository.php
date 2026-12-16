<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Core\TenantContext;

/**
 * Base for tenant tables: every query adds `school_id = ?` from the tenant
 * context, and branch-limited users get `branch_id IN (...)` as well.
 */
abstract class TenantRepository extends Repository
{
    public function __construct(Database $db, protected readonly TenantContext $tenant)
    {
        parent::__construct($db);
    }

    protected function schoolId(): int
    {
        return $this->tenant->schoolId();
    }

    /**
     * SQL fragment for a branch scope: null = all branches, [] = none, list = those ids.
     *
     * @param list<int>|null $branchIds
     * @return array{0: string, 1: list<int>}
     */
    protected static function branchFilter(?array $branchIds, string $column): array
    {
        if ($branchIds === null) {
            return ['', []];
        }
        if ($branchIds === []) {
            return [' AND 1 = 0', []];
        }
        return [' AND ' . $column . ' IN (' . implode(', ', array_fill(0, count($branchIds), '?')) . ')', array_values(array_map('intval', $branchIds))];
    }
}

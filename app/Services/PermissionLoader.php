<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Session;
use App\Core\TenantContext;
use App\Repositories\PermissionRepository;

/**
 * Works out a user's effective permissions (code => branch ids, null for all
 * branches) and caches them in the session until users.access_version moves.
 */
final class PermissionLoader
{
    public function __construct(
        private readonly PermissionRepository $permissions,
        private readonly Session $session,
        private readonly TenantContext $tenant,
    ) {
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, list<int>|null>
     */
    public function forUser(array $user): array
    {
        $schoolId = $user['school_id'] === null ? null : (int) $user['school_id'];
        $cache = $this->session->get('_perms');
        $stamp = ['user' => (int) $user['id'], 'school' => $schoolId, 'version' => (int) $user['access_version']];
        if (is_array($cache) && ($cache['stamp'] ?? null) === $stamp) {
            $permissions = $cache['permissions'];
        } else {
            $permissions = self::merge($this->permissions->effectiveForUser((int) $user['id'], $schoolId));
            $this->session->set('_perms', ['stamp' => $stamp, 'permissions' => $permissions]);
        }
        // The plan is applied after the cache, so a plan change takes effect on the next request.
        return $this->tenant->has() ? PlanFeatures::filter($permissions, $this->tenant->school()) : $permissions;
    }

    /**
     * Folds role rows into code => scope. An all-branches grant wins over branch grants.
     *
     * @param list<array{code: string, branch_id: int|null}> $rows
     * @return array<string, list<int>|null>
     */
    public static function merge(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $code = $row['code'];
            if (array_key_exists($code, $result) && $result[$code] === null) {
                continue;
            }
            if ($row['branch_id'] === null) {
                $result[$code] = null;
                continue;
            }
            $result[$code] ??= [];
            if (!in_array($row['branch_id'], $result[$code], true)) {
                $result[$code][] = $row['branch_id'];
            }
        }
        ksort($result);
        return $result;
    }
}

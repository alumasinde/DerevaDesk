<?php

declare(strict_types=1);

namespace App\Repositories;

/** The permission catalogue (system-wide) and a user's effective permissions. */
final class PermissionRepository extends Repository
{
    /**
     * School permissions grouped by module, for the role editor.
     *
     * @return list<array{module: array<string, mixed>, permissions: list<array<string, mixed>>}>
     */
    public function schoolCatalogue(): array
    {
        return $this->catalogue(false);
    }

    /**
     * Platform permissions grouped by module, for the platform role editor.
     *
     * @return list<array{module: array<string, mixed>, permissions: list<array<string, mixed>>}>
     */
    public function platformCatalogue(): array
    {
        return $this->catalogue(true);
    }

    /** @return list<int> */
    public function platformPermissionIds(): array
    {
        return array_map('intval', array_column($this->db->all('SELECT id FROM permissions WHERE is_platform = 1 AND deleted_at IS NULL'), 'id'));
    }

    /** @return list<array{module: array<string, mixed>, permissions: list<array<string, mixed>>}> */
    private function catalogue(bool $platform): array
    {
        $rows = $this->db->all(
            'SELECT p.id, p.code, p.name, p.is_sensitive, m.id AS module_id, m.code AS module_code, m.name AS module_name
               FROM permissions p JOIN permission_modules m ON m.id = p.permission_module_id
              WHERE p.is_platform = ? AND p.deleted_at IS NULL
              ORDER BY m.sort_order, p.sort_order',
            [$platform ? 1 : 0],
        );
        $groups = [];
        foreach ($rows as $row) {
            $key = (int) $row['module_id'];
            $groups[$key] ??= ['module' => ['code' => $row['module_code'], 'name' => $row['module_name']], 'permissions' => []];
            $groups[$key]['permissions'][] = $row;
        }
        return array_values($groups);
    }

    /** @return list<int> */
    public function schoolPermissionIds(): array
    {
        return array_map('intval', array_column($this->db->all('SELECT id FROM permissions WHERE is_platform = 0 AND deleted_at IS NULL'), 'id'));
    }

    /** @param list<int> $ids @return array<int, string> id => code */
    public function codesFor(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->all('SELECT id, code FROM permissions WHERE id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')', array_values($ids));
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['id']] = (string) $row['code'];
        }
        return $map;
    }

    /**
     * Every permission a user holds through live role assignments, with the branch of each assignment.
     *
     * @return list<array{code: string, branch_id: int|null}>
     */
    public function effectiveForUser(int $userId, ?int $schoolId): array
    {
        $rows = $this->db->all(
            'SELECT p.code, ur.branch_id
               FROM user_roles ur
               JOIN roles r ON r.id = ur.role_id AND r.deleted_at IS NULL
               JOIN role_permissions rp ON rp.role_id = r.id
               JOIN permissions p ON p.id = rp.permission_id AND p.deleted_at IS NULL
               LEFT JOIN branches b ON b.id = ur.branch_id
              WHERE ur.user_id = ? AND ur.deleted_at IS NULL
                AND (r.school_id <=> ?) AND (ur.branch_id IS NULL OR b.deleted_at IS NULL)
                AND p.is_platform = r.is_platform',
            [$userId, $schoolId],
        );
        return array_map(static fn (array $r): array => ['code' => (string) $r['code'], 'branch_id' => $r['branch_id'] === null ? null : (int) $r['branch_id']], $rows);
    }

    /**
     * What platform support can see when they open a school: the non-sensitive school
     * permissions that only read (codes whose action has "view" in it, and the reports).
     *
     * @return list<string>
     */
    public function supportViewCodes(): array
    {
        $codes = array_column($this->db->all('SELECT code FROM permissions WHERE is_platform = 0 AND is_sensitive = 0 AND deleted_at IS NULL'), 'code');
        return array_values(array_filter($codes, static function (string $code): bool {
            $action = substr($code, (int) strrpos($code, '.') + 1);
            return str_contains($action, 'view') || (str_starts_with($code, 'reports.') && $action !== 'export');
        }));
    }
}

<?php

declare(strict_types=1);

namespace App\Repositories;

final class RoleRepository extends TenantRepository
{
    /** @return list<array<string, mixed>> roles of the school with permission and staff counts */
    public function list(): array
    {
        return $this->db->all(
            'SELECT r.*,
                    (SELECT COUNT(*) FROM role_permissions rp WHERE rp.role_id = r.id) AS permission_count,
                    (SELECT COUNT(DISTINCT ur.user_id) FROM user_roles ur JOIN users u ON u.id = ur.user_id AND u.deleted_at IS NULL
                      WHERE ur.role_id = r.id AND ur.deleted_at IS NULL) AS user_count
               FROM roles r WHERE r.school_id = ? AND r.deleted_at IS NULL
              ORDER BY r.is_locked DESC, r.name',
            [$this->schoolId()],
        );
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->one('SELECT * FROM roles WHERE id = ? AND school_id = ? AND deleted_at IS NULL', [$id, $this->schoolId()]);
    }

    public function nameTaken(string $name, ?int $exceptId = null): bool
    {
        return $this->db->value('SELECT 1 FROM roles WHERE school_id = ? AND name = ? AND deleted_at IS NULL AND id <> ?', [$this->schoolId(), $name, $exceptId ?? 0]) !== null;
    }

    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        return $this->insert('roles', ['school_id' => $this->schoolId()] + $values);
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $this->updateWhere('roles', $values, ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    public function softDelete(int $id): void
    {
        $this->updateWhere('roles', ['deleted_at' => $this->db->now()], ['id' => $id, 'school_id' => $this->schoolId()]);
        $this->db->run('UPDATE user_roles SET deleted_at = ?, updated_at = ? WHERE role_id = ? AND school_id = ? AND deleted_at IS NULL', [$this->db->now(), $this->db->now(), $id, $this->schoolId()]);
    }

    /** @return list<int> */
    public function permissionIds(int $roleId): array
    {
        return array_map('intval', array_column($this->db->all(
            'SELECT rp.permission_id FROM role_permissions rp JOIN roles r ON r.id = rp.role_id WHERE rp.role_id = ? AND r.school_id = ?',
            [$roleId, $this->schoolId()],
        ), 'permission_id'));
    }

    /** @param list<int> $permissionIds */
    public function setPermissions(int $roleId, array $permissionIds): void
    {
        if ($this->find($roleId) === null) {
            return;
        }
        $this->db->run('DELETE FROM role_permissions WHERE role_id = ?', [$roleId]);
        foreach (array_unique($permissionIds) as $permissionId) {
            $this->db->run('INSERT INTO role_permissions (role_id, permission_id, created_at) VALUES (?, ?, ?)', [$roleId, $permissionId, $this->db->now()]);
        }
    }

    /** User ids holding a role (to clear their cached permissions). @return list<int> */
    public function userIdsWithRole(int $roleId): array
    {
        return array_map('intval', array_column($this->db->all(
            'SELECT DISTINCT user_id FROM user_roles WHERE role_id = ? AND school_id = ? AND deleted_at IS NULL',
            [$roleId, $this->schoolId()],
        ), 'user_id'));
    }

    /** Copies the school role templates into a new school. Returns template code => new role id. @return array<string, int> */
    public function copyTemplatesForNewSchool(int $schoolId): array
    {
        $templates = $this->db->all('SELECT * FROM roles WHERE school_id IS NULL AND is_template = 1 AND is_platform = 0 AND deleted_at IS NULL ORDER BY id');
        $map = [];
        foreach ($templates as $template) {
            $roleId = $this->insert('roles', [
                'school_id' => $schoolId,
                'template_code' => $template['template_code'],
                'name' => $template['name'],
                'description' => $template['description'],
                'default_scope_all_branches' => $template['default_scope_all_branches'],
                'is_template' => 0,
                'is_locked' => $template['is_locked'],
                'is_platform' => 0,
            ]);
            $this->db->run(
                'INSERT INTO role_permissions (role_id, permission_id, created_at) SELECT ?, permission_id, ? FROM role_permissions WHERE role_id = ?',
                [$roleId, $this->db->now(), (int) $template['id']],
            );
            $map[(string) $template['template_code']] = $roleId;
        }
        return $map;
    }

    /** @return list<array<string, mixed>> live assignments of a user, with role and branch names */
    public function assignments(int $userId): array
    {
        return $this->db->all(
            'SELECT ur.*, r.name AS role_name, r.is_locked, b.name AS branch_name
               FROM user_roles ur
               JOIN roles r ON r.id = ur.role_id AND r.deleted_at IS NULL
               LEFT JOIN branches b ON b.id = ur.branch_id
              WHERE ur.user_id = ? AND ur.school_id = ? AND ur.deleted_at IS NULL
              ORDER BY r.name, b.name',
            [$userId, $this->schoolId()],
        );
    }

    /** @return array<string, mixed>|null */
    public function findAssignment(int $assignmentId): ?array
    {
        return $this->db->one('SELECT * FROM user_roles WHERE id = ? AND school_id = ? AND deleted_at IS NULL', [$assignmentId, $this->schoolId()]);
    }

    public function hasAssignment(int $userId, int $roleId, ?int $branchId): bool
    {
        return $this->db->value(
            'SELECT 1 FROM user_roles WHERE user_id = ? AND role_id = ? AND (branch_id <=> ?) AND school_id = ? AND deleted_at IS NULL',
            [$userId, $roleId, $branchId, $this->schoolId()],
        ) !== null;
    }

    public function assign(int $userId, int $roleId, ?int $branchId, ?int $grantedBy): int
    {
        return $this->insert('user_roles', [
            'school_id' => $this->schoolId(),
            'user_id' => $userId,
            'role_id' => $roleId,
            'branch_id' => $branchId,
            'granted_by_user_id' => $grantedBy,
            'granted_at' => $this->db->now(),
        ]);
    }

    public function assignForNewSchool(int $schoolId, int $userId, int $roleId): void
    {
        $this->insert('user_roles', ['school_id' => $schoolId, 'user_id' => $userId, 'role_id' => $roleId, 'branch_id' => null, 'granted_at' => $this->db->now()]);
    }

    public function revoke(int $assignmentId): void
    {
        $this->updateWhere('user_roles', ['deleted_at' => $this->db->now()], ['id' => $assignmentId, 'school_id' => $this->schoolId()]);
    }

    /**
     * Active users who can still run the school: they hold both guard permissions on all branches.
     *
     * @param list<string> $permissions
     */
    public function countGuardians(array $permissions): int
    {
        $placeholders = implode(', ', array_fill(0, count($permissions), '?'));
        return (int) $this->db->value(
            "SELECT COUNT(*) FROM (
                SELECT u.id
                  FROM users u
                  JOIN user_roles ur ON ur.user_id = u.id AND ur.deleted_at IS NULL AND ur.branch_id IS NULL
                  JOIN roles r ON r.id = ur.role_id AND r.deleted_at IS NULL
                  JOIN role_permissions rp ON rp.role_id = r.id
                  JOIN permissions p ON p.id = rp.permission_id
                 WHERE u.school_id = ? AND u.deleted_at IS NULL AND u.is_active = 1 AND p.code IN ({$placeholders})
                 GROUP BY u.id
                HAVING COUNT(DISTINCT p.code) = ?
             ) guardians",
            [$this->schoolId(), ...$permissions, count($permissions)],
        );
    }
}

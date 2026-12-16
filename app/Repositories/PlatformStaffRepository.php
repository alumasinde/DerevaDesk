<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\Paginator;
use App\Support\Phone;

/**
 * Platform staff (users with no school), platform roles and who holds them.
 * Nothing here belongs to a school, so no query is scoped by one.
 */
final class PlatformStaffRepository extends Repository
{
    /** @param array{q?: string, status?: string} $filters */
    public function list(array $filters, int $page): Paginator
    {
        $where = 'u.school_id IS NULL AND u.deleted_at IS NULL';
        $params = [];
        $where .= match ($filters['status'] ?? '') {
            'inactive' => ' AND u.is_active = 0',
            'active' => ' AND u.is_active = 1',
            default => '',
        };
        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $where .= ' AND (u.first_name LIKE ? OR u.middle_name LIKE ? OR u.last_name LIKE ? OR u.phone LIKE ? OR u.email LIKE ?)';
            $term = self::like($search);
            array_push($params, $term, $term, $term, self::like(Phone::searchTerm($search)), $term);
        }
        return $this->paginate(
            "SELECT u.id, u.first_name, u.middle_name, u.last_name, u.phone, u.email, u.is_active, u.last_login_at,
                    (SELECT GROUP_CONCAT(DISTINCT r.name ORDER BY r.name SEPARATOR ', ')
                       FROM user_roles ur JOIN roles r ON r.id = ur.role_id
                      WHERE ur.user_id = u.id AND ur.deleted_at IS NULL AND r.deleted_at IS NULL) AS role_names
               FROM users u WHERE {$where} ORDER BY u.is_active DESC, u.last_name, u.first_name",
            "SELECT COUNT(*) FROM users u WHERE {$where}",
            $params,
            $page,
        );
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->one('SELECT * FROM users WHERE id = ? AND school_id IS NULL AND deleted_at IS NULL', [$id]);
    }

    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        return $this->insert('users', ['school_id' => null] + $values);
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $this->db->run(
            'UPDATE users SET ' . implode(', ', array_map(static fn (string $c): string => "{$c} = ?", array_keys($values))) . ', updated_at = ? WHERE id = ? AND school_id IS NULL',
            [...array_values($values), $this->db->now(), $id],
        );
    }

    /** Clears cached permissions for these platform users. @param list<int> $userIds */
    public function bumpAccessVersion(array $userIds): void
    {
        if ($userIds === []) {
            return;
        }
        $placeholders = implode(', ', array_fill(0, count($userIds), '?'));
        $this->db->run("UPDATE users SET access_version = access_version + 1 WHERE school_id IS NULL AND id IN ({$placeholders})", array_values($userIds));
    }

    /** @return list<array<string, mixed>> platform roles with permission and staff counts */
    public function roles(): array
    {
        return $this->db->all(
            'SELECT r.*,
                    (SELECT COUNT(*) FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id AND p.deleted_at IS NULL WHERE rp.role_id = r.id) AS permission_count,
                    (SELECT COUNT(DISTINCT ur.user_id) FROM user_roles ur JOIN users u ON u.id = ur.user_id AND u.deleted_at IS NULL
                      WHERE ur.role_id = r.id AND ur.deleted_at IS NULL) AS user_count
               FROM roles r WHERE r.school_id IS NULL AND r.is_platform = 1 AND r.deleted_at IS NULL
              ORDER BY r.is_locked DESC, r.name',
        );
    }

    /** @return array<string, mixed>|null */
    public function role(int $id): ?array
    {
        return $this->db->one('SELECT * FROM roles WHERE id = ? AND school_id IS NULL AND is_platform = 1 AND deleted_at IS NULL', [$id]);
    }

    public function roleNameTaken(string $name, ?int $exceptId = null): bool
    {
        return $this->db->value(
            'SELECT 1 FROM roles WHERE school_id IS NULL AND is_platform = 1 AND name = ? AND deleted_at IS NULL AND id <> ?',
            [$name, $exceptId ?? 0],
        ) !== null;
    }

    /** @param array<string, mixed> $values */
    public function createRole(array $values): int
    {
        return $this->insert('roles', ['school_id' => null, 'is_platform' => 1, 'is_template' => 0, 'is_locked' => 0, 'default_scope_all_branches' => 1] + $values);
    }

    /** @param array<string, mixed> $values */
    public function updateRole(int $id, array $values): void
    {
        $this->updateWhere('roles', $values, ['id' => $id, 'is_platform' => 1]);
    }

    public function deleteRole(int $id): void
    {
        $now = $this->db->now();
        $this->updateWhere('roles', ['deleted_at' => $now], ['id' => $id, 'is_platform' => 1]);
        $this->db->run('UPDATE user_roles SET deleted_at = ?, updated_at = ? WHERE role_id = ? AND school_id IS NULL AND deleted_at IS NULL', [$now, $now, $id]);
    }

    /** @return list<int> live permission ids of a platform role */
    public function permissionIds(int $roleId): array
    {
        return array_map('intval', array_column($this->db->all(
            'SELECT rp.permission_id FROM role_permissions rp JOIN roles r ON r.id = rp.role_id JOIN permissions p ON p.id = rp.permission_id
              WHERE rp.role_id = ? AND r.is_platform = 1 AND p.deleted_at IS NULL',
            [$roleId],
        ), 'permission_id'));
    }

    /** @param list<int> $permissionIds */
    public function setPermissions(int $roleId, array $permissionIds): void
    {
        if ($this->role($roleId) === null) {
            return;
        }
        $this->db->run('DELETE FROM role_permissions WHERE role_id = ?', [$roleId]);
        foreach (array_unique($permissionIds) as $permissionId) {
            $this->db->run('INSERT INTO role_permissions (role_id, permission_id, created_at) VALUES (?, ?, ?)', [$roleId, $permissionId, $this->db->now()]);
        }
    }

    /** @return list<int> platform users holding a role */
    public function userIdsWithRole(int $roleId): array
    {
        return array_map('intval', array_column($this->db->all(
            'SELECT DISTINCT user_id FROM user_roles WHERE role_id = ? AND school_id IS NULL AND deleted_at IS NULL',
            [$roleId],
        ), 'user_id'));
    }

    /** @return list<array<string, mixed>> live role assignments of a platform user */
    public function assignments(int $userId): array
    {
        return $this->db->all(
            'SELECT ur.*, r.name AS role_name, r.is_locked
               FROM user_roles ur JOIN roles r ON r.id = ur.role_id AND r.deleted_at IS NULL AND r.is_platform = 1
              WHERE ur.user_id = ? AND ur.school_id IS NULL AND ur.deleted_at IS NULL
              ORDER BY r.name',
            [$userId],
        );
    }

    /** @return array<string, mixed>|null */
    public function assignment(int $id): ?array
    {
        return $this->db->one('SELECT * FROM user_roles WHERE id = ? AND school_id IS NULL AND deleted_at IS NULL', [$id]);
    }

    public function hasRole(int $userId, int $roleId): bool
    {
        return $this->db->value('SELECT 1 FROM user_roles WHERE user_id = ? AND role_id = ? AND school_id IS NULL AND deleted_at IS NULL', [$userId, $roleId]) !== null;
    }

    public function assign(int $userId, int $roleId, ?int $grantedBy): int
    {
        return $this->insert('user_roles', [
            'school_id' => null, 'user_id' => $userId, 'role_id' => $roleId, 'branch_id' => null,
            'granted_by_user_id' => $grantedBy, 'granted_at' => $this->db->now(),
        ]);
    }

    public function revoke(int $assignmentId): void
    {
        $this->updateWhere('user_roles', ['deleted_at' => $this->db->now()], ['id' => $assignmentId]);
    }

    /**
     * Active platform users who hold every one of these permissions through a live platform role.
     *
     * @param list<string> $permissions
     */
    public function countHolding(array $permissions): int
    {
        $placeholders = implode(', ', array_fill(0, count($permissions), '?'));
        return (int) $this->db->value(
            "SELECT COUNT(*) FROM (
                SELECT u.id
                  FROM users u
                  JOIN user_roles ur ON ur.user_id = u.id AND ur.deleted_at IS NULL AND ur.school_id IS NULL
                  JOIN roles r ON r.id = ur.role_id AND r.deleted_at IS NULL AND r.is_platform = 1
                  JOIN role_permissions rp ON rp.role_id = r.id
                  JOIN permissions p ON p.id = rp.permission_id AND p.deleted_at IS NULL
                 WHERE u.school_id IS NULL AND u.deleted_at IS NULL AND u.is_active = 1 AND p.code IN ({$placeholders})
                 GROUP BY u.id
                HAVING COUNT(DISTINCT p.code) = ?
             ) keepers",
            [...$permissions, count($permissions)],
        );
    }
}

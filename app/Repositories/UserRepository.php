<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\Paginator;
use App\Support\Phone;

final class UserRepository extends TenantRepository
{
    /** Login looks across schools: a phone or email belongs to one user anywhere. @return array<string, mixed>|null */
    public function findForLoginAcrossSchools(string $email, ?string $phone): ?array
    {
        return $this->db->one(
            'SELECT u.*, s.slug AS school_slug
               FROM users u LEFT JOIN schools s ON s.id = u.school_id AND s.deleted_at IS NULL
              WHERE u.deleted_at IS NULL AND (u.email = ? OR u.phone = ?)
              LIMIT 1',
            [$email, $phone ?? '-'],
        );
    }

    /**
     * Demo sign-in (APP_DEMO): the first active user of the demo school holding a
     * role copied from this template ('owner', 'accounts_clerk', 'instructor').
     *
     * @return array<string, mixed>|null
     */
    public function findForDemoRole(string $schoolSlug, string $templateCode): ?array
    {
        return $this->db->one(
            'SELECT u.*, s.slug AS school_slug
               FROM users u
               JOIN schools s ON s.id = u.school_id AND s.deleted_at IS NULL
               JOIN user_roles ur ON ur.user_id = u.id AND ur.deleted_at IS NULL
               JOIN roles r ON r.id = ur.role_id AND r.deleted_at IS NULL
              WHERE u.deleted_at IS NULL AND u.is_active = 1
                AND s.slug = ? AND r.template_code = ?
              ORDER BY u.id
              LIMIT 1',
            [$schoolSlug, $templateCode],
        );
    }

    /** The signed-in user for the session, wherever their school is. @return array<string, mixed>|null */
    public function findForSessionAcrossSchools(int $id): ?array
    {
        return $this->db->one(
            'SELECT u.*, s.slug AS school_slug FROM users u LEFT JOIN schools s ON s.id = u.school_id
              WHERE u.id = ? AND u.deleted_at IS NULL AND u.is_active = 1
                AND (u.school_id IS NULL OR (s.id IS NOT NULL AND s.deleted_at IS NULL))',
            [$id],
        );
    }

    public function phoneTakenAcrossSchools(string $phone, ?int $exceptId = null): bool
    {
        return $this->db->value('SELECT 1 FROM users WHERE phone = ? AND id <> ?', [$phone, $exceptId ?? 0]) !== null;
    }

    public function emailTakenAcrossSchools(string $email, ?int $exceptId = null): bool
    {
        return $this->db->value('SELECT 1 FROM users WHERE email = ? AND id <> ?', [$email, $exceptId ?? 0]) !== null;
    }

    /**
     * Staff list. A branch-limited viewer sees staff who hold a role in one of their branches.
     *
     * @param list<int>|null $branchIds
     */
    public function list(?array $branchIds, string $search, string $status, int $page, ?string $sort = null, ?string $dir = null): Paginator
    {
        $where = 'u.school_id = ?';
        $params = [$this->schoolId()];
        $where .= match ($status) {
            'deleted' => ' AND u.deleted_at IS NOT NULL',
            'inactive' => ' AND u.deleted_at IS NULL AND u.is_active = 0',
            default => ' AND u.deleted_at IS NULL',
        };
        if ($search !== '') {
            $where .= ' AND (u.first_name LIKE ? OR u.middle_name LIKE ? OR u.last_name LIKE ? OR u.phone LIKE ? OR u.email LIKE ?)';
            $term = self::like($search);
            array_push($params, $term, $term, $term, self::like(Phone::searchTerm($search)), $term);
        }
        if ($branchIds !== null) {
            [$branchSql, $branchParams] = self::branchFilter($branchIds, 'ur.branch_id');
            $where .= ' AND EXISTS (SELECT 1 FROM user_roles ur WHERE ur.user_id = u.id AND ur.deleted_at IS NULL' . $branchSql . ')';
            array_push($params, ...$branchParams);
        }
        $order = self::orderBy(['name' => 'u.last_name', 'login' => 'u.last_login_at'], $sort, $dir, 'u.last_name');
        return $this->paginate(
            "SELECT u.id, u.first_name, u.middle_name, u.last_name, u.phone, u.email, u.is_active, u.last_login_at, u.deleted_at,
                    (SELECT GROUP_CONCAT(DISTINCT r.name ORDER BY r.name SEPARATOR ', ')
                       FROM user_roles ur2 JOIN roles r ON r.id = ur2.role_id
                      WHERE ur2.user_id = u.id AND ur2.deleted_at IS NULL AND r.deleted_at IS NULL) AS role_names
               FROM users u WHERE {$where} ORDER BY {$order}, u.first_name",
            "SELECT COUNT(*) FROM users u WHERE {$where}",
            $params,
            $page,
        );
    }

    /** @return array<string, mixed>|null */
    public function find(int $id, bool $withDeleted = false): ?array
    {
        return $this->db->one(
            'SELECT * FROM users WHERE id = ? AND school_id = ?' . ($withDeleted ? '' : ' AND deleted_at IS NULL'),
            [$id, $this->schoolId()],
        );
    }

    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        return $this->insert('users', ['school_id' => $this->schoolId()] + $values);
    }

    /** Owner account for a new school, created before any tenant context exists. @param array<string, mixed> $values */
    public function createForNewSchool(int $schoolId, array $values): int
    {
        return $this->insert('users', ['school_id' => $schoolId] + $values);
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $this->updateWhere('users', $values, ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    public function softDelete(int $id): void
    {
        $this->updateWhere('users', ['deleted_at' => $this->db->now(), 'is_active' => 0], ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    public function restore(int $id): void
    {
        $this->updateWhere('users', ['deleted_at' => null], ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    /** Password and login stamps for the signed-in user (found through the session). */
    public function updateSelf(int $id, array $values): void
    {
        $this->updateWhere('users', $values, ['id' => $id]);
    }

    /** Clears cached permissions for these users by bumping their access version. @param list<int> $userIds */
    public function bumpAccessVersion(array $userIds): void
    {
        if ($userIds === []) {
            return;
        }
        $placeholders = implode(', ', array_fill(0, count($userIds), '?'));
        $this->db->run("UPDATE users SET access_version = access_version + 1 WHERE school_id = ? AND id IN ({$placeholders})", [$this->schoolId(), ...array_values($userIds)]);
    }
}

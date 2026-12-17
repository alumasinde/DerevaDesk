<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\Paginator;

/** Compliance alerts: expiries coming up and branches short of instructors. */
final class AlertRepository extends TenantRepository
{
    private const SELECT = 'SELECT a.*, t.code AS type_code, t.name AS type_name, b.name AS branch_name
               FROM alerts a
               JOIN alert_types t ON t.id = a.alert_type_id
               LEFT JOIN branches b ON b.id = a.branch_id';

    /**
     * Things whose watched date is on or before $until, for opening alerts.
     *
     * @return list<array{type: string, subject_type: string, subject_id: int, branch_id: int|null, label: string, due_on: string}>
     */
    public function expiriesUpTo(string $until): array
    {
        $schoolId = $this->schoolId();
        $rows = $this->db->all(
            "SELECT 'insurance_expiry' AS type, 'vehicle' AS subject_type, v.id AS subject_id, v.branch_id, v.plate AS label, v.insurance_expires_on AS due_on
               FROM vehicles v JOIN branches b ON b.id = v.branch_id AND b.deleted_at IS NULL
              WHERE v.school_id = ? AND v.deleted_at IS NULL AND v.insurance_expires_on IS NOT NULL AND v.insurance_expires_on <= ?
             UNION ALL
             SELECT 'inspection_expiry', 'vehicle', v.id, v.branch_id, v.plate, v.inspection_expires_on
               FROM vehicles v JOIN branches b ON b.id = v.branch_id AND b.deleted_at IS NULL
              WHERE v.school_id = ? AND v.deleted_at IS NULL AND v.inspection_expires_on IS NOT NULL AND v.inspection_expires_on <= ?
             UNION ALL
             SELECT 'instructor_licence_expiry', 'instructor', i.id, i.branch_id,
                    CONCAT(u.first_name, ' ', u.last_name), i.licence_expires_on
               FROM instructors i
               JOIN users u ON u.id = i.user_id
               JOIN branches b ON b.id = i.branch_id AND b.deleted_at IS NULL
              WHERE i.school_id = ? AND i.deleted_at IS NULL AND i.is_active = 1 AND u.deleted_at IS NULL AND u.is_active = 1
                AND i.licence_expires_on IS NOT NULL AND i.licence_expires_on <= ?
             UNION ALL
             SELECT 'medical_fitness_expiry', 'instructor', i.id, i.branch_id,
                    CONCAT(u.first_name, ' ', u.last_name), i.medical_fitness_expires_on
               FROM instructors i
               JOIN users u ON u.id = i.user_id
               JOIN branches b ON b.id = i.branch_id AND b.deleted_at IS NULL
              WHERE i.school_id = ? AND i.deleted_at IS NULL AND i.is_active = 1 AND u.deleted_at IS NULL AND u.is_active = 1
                AND i.medical_fitness_expires_on IS NOT NULL AND i.medical_fitness_expires_on <= ?
             UNION ALL
             SELECT 'dci_clearance_expiry', 'instructor', i.id, i.branch_id,
                    CONCAT(u.first_name, ' ', u.last_name), i.dci_clearance_expires_on
               FROM instructors i
               JOIN users u ON u.id = i.user_id
               JOIN branches b ON b.id = i.branch_id AND b.deleted_at IS NULL
              WHERE i.school_id = ? AND i.deleted_at IS NULL AND i.is_active = 1 AND u.deleted_at IS NULL AND u.is_active = 1
                AND i.dci_clearance_expires_on IS NOT NULL AND i.dci_clearance_expires_on <= ?
             UNION ALL
             SELECT 'school_licence_expiry', 'school', s.id, NULL, s.name, s.licence_expires_on
               FROM schools s
              WHERE s.id = ? AND s.licence_expires_on IS NOT NULL AND s.licence_expires_on <= ?
             UNION ALL
             SELECT 'annual_report', 'school', s.id, NULL, s.name,
                    CAST(CONCAT(IF(CURDATE() > MAKEDATE(YEAR(CURDATE()), 31), YEAR(CURDATE()) + 1, YEAR(CURDATE())), '-01-31') AS DATE)
               FROM schools s
              WHERE s.id = ? AND CAST(CONCAT(IF(CURDATE() > MAKEDATE(YEAR(CURDATE()), 31), YEAR(CURDATE()) + 1, YEAR(CURDATE())), '-01-31') AS DATE) <= ?",
            [$schoolId, $until, $schoolId, $until, $schoolId, $until, $schoolId, $until, $schoolId, $until, $schoolId, $until, $schoolId, $until],
        );
        return array_map(static fn (array $r): array => [
            'type' => (string) $r['type'],
            'subject_type' => (string) $r['subject_type'],
            'subject_id' => (int) $r['subject_id'],
            'branch_id' => $r['branch_id'] === null ? null : (int) $r['branch_id'],
            'label' => (string) $r['label'],
            'due_on' => (string) $r['due_on'],
        ], $rows);
    }

    /**
     * The date each live subject has now, keyed "type:subject_id". Missing key = the subject is gone,
     * deleted or (for instructors) no longer active.
     *
     * @return array<string, string|null>
     */
    public function currentDates(): array
    {
        $rows = $this->expiriesUpTo('9999-12-31');
        $map = [];
        foreach ($rows as $r) {
            $map[$r['type'] . ':' . $r['subject_id']] = $r['due_on'];
        }
        return $map;
    }

    /**
     * Qualified instructors per live branch: active, not deleted, licence not expired (empty counts).
     *
     * @return list<array{branch_id: int, branch_name: string, qualified: int}>
     */
    public function instructorCounts(string $today): array
    {
        $rows = $this->db->all(
            'SELECT b.id AS branch_id, b.name AS branch_name,
                    COUNT(i.id) AS qualified
               FROM branches b
               LEFT JOIN instructors i ON i.branch_id = b.id AND i.school_id = b.school_id AND i.deleted_at IS NULL AND i.is_active = 1
                    AND (i.licence_expires_on IS NULL OR i.licence_expires_on >= ?)
                    AND EXISTS (SELECT 1 FROM users u WHERE u.id = i.user_id AND u.deleted_at IS NULL AND u.is_active = 1)
              WHERE b.school_id = ? AND b.deleted_at IS NULL AND b.is_active = 1
              GROUP BY b.id, b.name
              ORDER BY b.name',
            [$today, $this->schoolId()],
        );
        return array_map(static fn (array $r): array => ['branch_id' => (int) $r['branch_id'], 'branch_name' => (string) $r['branch_name'], 'qualified' => (int) $r['qualified']], $rows);
    }

    /** Any alert (open or closed) for this thing and date, so a closed one isn't reopened. */
    public function existsFor(int $typeId, string $subjectType, int $subjectId, ?string $dueOn): bool
    {
        return (bool) $this->db->value(
            'SELECT COUNT(*) FROM alerts WHERE school_id = ? AND alert_type_id = ? AND subject_type = ? AND subject_id = ? AND (due_on <=> ?) AND deleted_at IS NULL',
            [$this->schoolId(), $typeId, $subjectType, $subjectId, $dueOn],
        );
    }

    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        return $this->insert('alerts', $values + ['school_id' => $this->schoolId(), 'opened_at' => $this->db->now()]);
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $this->updateWhere('alerts', $values, ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    /** Open alerts of the school, oldest due first. @return list<array<string, mixed>> */
    public function open(): array
    {
        return $this->db->all(
            self::SELECT . ' WHERE a.school_id = ? AND a.resolved_at IS NULL AND a.deleted_at IS NULL ORDER BY (a.due_on IS NULL), a.due_on, a.id',
            [$this->schoolId()],
        );
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE a.id = ? AND a.school_id = ? AND a.deleted_at IS NULL', [$id, $this->schoolId()]);
    }

    /**
     * Open alerts the user can see. School-wide alerts (no branch) need all branches.
     *
     * @param list<int>|null $branchIds
     */
    public function list(?array $branchIds, string $status, ?int $branchId, int $page): Paginator
    {
        $where = 'a.school_id = ? AND a.deleted_at IS NULL';
        $params = [$this->schoolId()];
        $where .= $status === 'resolved' ? ' AND a.resolved_at IS NOT NULL' : ' AND a.resolved_at IS NULL';
        [$scopeSql, $scopeParams] = self::visible($branchIds);
        $where .= $scopeSql;
        array_push($params, ...$scopeParams);
        if ($branchId !== null) {
            $where .= ' AND a.branch_id = ?';
            $params[] = $branchId;
        }
        $order = $status === 'resolved' ? 'a.resolved_at DESC, a.id DESC' : '(a.due_on IS NULL), a.due_on, a.id';
        return $this->paginate(
            self::SELECT . " WHERE {$where} ORDER BY {$order}",
            "SELECT COUNT(*) FROM alerts a WHERE {$where}",
            $params,
            $page,
        );
    }

    /**
     * Open alerts per branch, for the dashboard. Key 0 holds school-wide alerts.
     *
     * @param list<int>|null $branchIds
     * @return array<int, int>
     */
    public function openCountByBranch(?array $branchIds): array
    {
        [$scopeSql, $scopeParams] = self::visible($branchIds);
        $rows = $this->db->all(
            'SELECT COALESCE(a.branch_id, 0) AS branch_id, COUNT(*) AS n FROM alerts a
              WHERE a.school_id = ? AND a.resolved_at IS NULL AND a.deleted_at IS NULL' . $scopeSql . '
              GROUP BY COALESCE(a.branch_id, 0)',
            [$this->schoolId(), ...$scopeParams],
        );
        $map = [];
        foreach ($rows as $r) {
            $map[(int) $r['branch_id']] = (int) $r['n'];
        }
        return $map;
    }

    /**
     * Open alerts the user can see, soonest first, for the dashboard's needs-action block.
     *
     * @param list<int>|null $branchIds
     * @return list<array<string, mixed>>
     */
    public function openVisible(?array $branchIds, int $limit = 10): array
    {
        [$scopeSql, $scopeParams] = self::visible($branchIds);
        return $this->db->all(
            self::SELECT . ' WHERE a.school_id = ? AND a.resolved_at IS NULL AND a.deleted_at IS NULL' . $scopeSql
                . ' ORDER BY (a.due_on IS NULL), a.due_on, a.id LIMIT ' . max(1, $limit),
            [$this->schoolId(), ...$scopeParams],
        );
    }

    /**
     * Active staff of the school who hold $permission in $branchId (null = only all-branch holders).
     *
     * @return list<array{id: int, first_name: string, phone: string}>
     */
    public function staffHolding(string $permission, ?int $branchId): array
    {
        $rows = $this->db->all(
            'SELECT DISTINCT u.id, u.first_name, u.phone
               FROM user_roles ur
               JOIN users u ON u.id = ur.user_id AND u.deleted_at IS NULL AND u.is_active = 1 AND u.school_id = ?
               JOIN roles r ON r.id = ur.role_id AND r.deleted_at IS NULL AND r.school_id = ?
               JOIN role_permissions rp ON rp.role_id = r.id
               JOIN permissions p ON p.id = rp.permission_id AND p.deleted_at IS NULL AND p.code = ?
              WHERE ur.deleted_at IS NULL AND ur.school_id = ? AND (ur.branch_id IS NULL OR ur.branch_id <=> ?)
              ORDER BY u.id',
            [$this->schoolId(), $this->schoolId(), $permission, $this->schoolId(), $branchId],
        );
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'first_name' => (string) $r['first_name'], 'phone' => (string) $r['phone']], $rows);
    }

    /**
     * School-wide alerts are visible only to users who cover all branches.
     *
     * @param list<int>|null $branchIds
     * @return array{0: string, 1: list<int>}
     */
    private static function visible(?array $branchIds): array
    {
        if ($branchIds === null) {
            return ['', []];
        }
        [$sql, $params] = self::branchFilter($branchIds, 'a.branch_id');
        return [$sql, $params];
    }
}

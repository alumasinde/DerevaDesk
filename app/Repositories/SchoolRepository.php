<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Schools are the tenants. Lookups by slug or id here are cross-tenant by
 * nature (they resolve the tenant), so their names say so.
 */
final class SchoolRepository extends Repository
{
    /** A school with its status and the plan flags the app checks (PlanFeatures). */
    private const SELECT = 'SELECT s.*, ss.code AS status_code, ss.name AS status_name,
               p.code AS plan_code, p.name AS plan_name, p.price_per_branch, p.max_vehicles, p.max_branches,
               p.has_compliance, p.has_reports, p.has_owner_dashboard, p.has_apply_pay, p.has_trust_sections,
               (SELECT MIN(i.due_on) FROM invoices i JOIN invoice_statuses ist ON ist.id = i.invoice_status_id
                 WHERE i.school_id = s.id AND ist.code = \'open\' AND i.deleted_at IS NULL) AS open_invoice_due_on
          FROM schools s
          JOIN school_statuses ss ON ss.id = s.school_status_id
          LEFT JOIN plans p ON p.id = s.plan_id';

    /** @return array<string, mixed>|null */
    public function findBySlugForTenantResolution(string $slug): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE s.slug = ? AND s.deleted_at IS NULL', [$slug]);
    }

    /** A deleted school, for bringing it back. @return array<string, mixed>|null */
    public function findDeletedAcrossSchoolsForPlatform(int $id): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE s.id = ? AND s.deleted_at IS NOT NULL', [$id]);
    }

    /** @return array<string, mixed>|null */
    public function findByIdAcrossSchoolsForPlatform(int $id): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE s.id = ? AND s.deleted_at IS NULL', [$id]);
    }

    public function slugTaken(string $slug): bool
    {
        return $this->db->value('SELECT 1 FROM schools WHERE slug = ?', [$slug]) !== null;
    }

    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        return $this->insert('schools', $values);
    }

    /** Updates the school of the current request (called with its id from the tenant context). @param array<string, mixed> $values */
    public function updateOwn(int $schoolId, array $values): void
    {
        $this->updateWhere('schools', $values, ['id' => $schoolId]);
    }

    /** @return list<array<string, mixed>> schools in trial or active, for background jobs */
    public function workingAcrossSchoolsForJobs(): array
    {
        return $this->db->all(self::SELECT . " WHERE s.deleted_at IS NULL AND ss.code IN ('trial', 'active') ORDER BY s.id");
    }

    /**
     * Closed schools whose data is due to be erased: closed by the owner, or deleted by platform
     * staff, on or before $before, and not erased yet.
     *
     * @return list<int>
     */
    public function closedBeforeAcrossSchoolsForJobs(string $before): array
    {
        return array_map('intval', array_column($this->db->all(
            "SELECT s.id FROM schools s JOIN school_statuses ss ON ss.id = s.school_status_id
              WHERE ss.code = 'cancelled' AND s.data_erased_at IS NULL AND COALESCE(s.closed_at, s.deleted_at) <= ?
              ORDER BY s.id",
            [$before],
        ), 'id'));
    }

    /** @param array<string, mixed> $values */
    public function updateAcrossSchoolsForPlatform(int $id, array $values): void
    {
        $this->updateWhere('schools', $values, ['id' => $id]);
    }

    /** @param array{q?: string, status?: string, plan?: string} $filters */
    public function listAcrossSchoolsForPlatform(array $filters, int $page): \App\Support\Paginator
    {
        $deleted = ($filters['status'] ?? '') === 'deleted';
        $where = $deleted ? ' WHERE s.deleted_at IS NOT NULL' : ' WHERE s.deleted_at IS NULL';
        $params = [];
        if ($deleted) {
            $filters['status'] = '';
        }
        if (($filters['q'] ?? '') !== '') {
            $where .= ' AND (s.name LIKE ? OR s.slug LIKE ? OR s.phone LIKE ?)';
            array_push($params, self::like($filters['q']), self::like($filters['q']), self::like($filters['q']));
        }
        if (($filters['status'] ?? '') !== '') {
            $where .= ' AND ss.code = ?';
            $params[] = $filters['status'];
        }
        if (($filters['plan'] ?? '') !== '') {
            $where .= ' AND p.code = ?';
            $params[] = $filters['plan'];
        }
        $select = str_replace(' FROM schools s', ',
               (SELECT COUNT(*) FROM branches b WHERE b.school_id = s.id AND b.deleted_at IS NULL) AS branch_count,
               (SELECT COUNT(*) FROM learners l WHERE l.school_id = s.id AND l.deleted_at IS NULL) AS learner_count
          FROM schools s', self::SELECT);
        return $this->paginate(
            $select . $where . ' ORDER BY s.created_at DESC, s.id DESC',
            'SELECT COUNT(*) FROM schools s JOIN school_statuses ss ON ss.id = s.school_status_id LEFT JOIN plans p ON p.id = s.plan_id' . $where,
            $params,
            $page,
        );
    }

    /** @return array<string, int> school status code => number of schools */
    public function countByStatusAcrossSchools(): array
    {
        $rows = $this->db->all('SELECT ss.code, COUNT(s.id) AS n FROM school_statuses ss LEFT JOIN schools s ON s.school_status_id = ss.id AND s.deleted_at IS NULL GROUP BY ss.code');
        return array_combine(array_column($rows, 'code'), array_map('intval', array_column($rows, 'n')));
    }

    /** @return list<array<string, mixed>> schools on trial whose trial ends within the days */
    public function trialsEndingAcrossSchools(string $from, string $to): array
    {
        return $this->db->all(self::SELECT . " WHERE s.deleted_at IS NULL AND ss.code = 'trial' AND s.trial_ends_on BETWEEN ? AND ? ORDER BY s.trial_ends_on", [$from, $to]);
    }

    /** Counts for one school's page in the platform portal. @return array<string, int> */
    public function usageAcrossSchools(int $schoolId): array
    {
        $row = $this->db->one(
            'SELECT (SELECT COUNT(*) FROM branches WHERE school_id = ? AND deleted_at IS NULL) AS branches,
                    (SELECT COUNT(*) FROM vehicles WHERE school_id = ? AND deleted_at IS NULL) AS vehicles,
                    (SELECT COUNT(*) FROM users WHERE school_id = ? AND deleted_at IS NULL) AS users,
                    (SELECT COUNT(*) FROM learners WHERE school_id = ? AND deleted_at IS NULL) AS learners',
            [$schoolId, $schoolId, $schoolId, $schoolId],
        ) ?? [];
        return array_map('intval', $row);
    }

    /** The owner to reach about billing: the first active user with the owner role. @return array<string, mixed>|null */
    public function ownerAcrossSchools(int $schoolId): ?array
    {
        return $this->db->one(
            "SELECT u.* FROM users u
               JOIN user_roles ur ON ur.user_id = u.id AND ur.deleted_at IS NULL
               JOIN roles r ON r.id = ur.role_id AND r.template_code = 'owner'
              WHERE u.school_id = ? AND u.is_active = 1 AND u.deleted_at IS NULL ORDER BY u.id LIMIT 1",
            [$schoolId],
        );
    }
}

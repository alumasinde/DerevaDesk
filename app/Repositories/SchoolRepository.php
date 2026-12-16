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
               p.has_compliance, p.has_reports, p.has_owner_dashboard
          FROM schools s
          JOIN school_statuses ss ON ss.id = s.school_status_id
          LEFT JOIN plans p ON p.id = s.plan_id';

    /** @return array<string, mixed>|null */
    public function findBySlugForTenantResolution(string $slug): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE s.slug = ? AND s.deleted_at IS NULL', [$slug]);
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
}

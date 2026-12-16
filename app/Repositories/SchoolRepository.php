<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Schools are the tenants. Lookups by slug or id here are cross-tenant by
 * nature (they resolve the tenant), so their names say so.
 */
final class SchoolRepository extends Repository
{
    /** @return array<string, mixed>|null */
    public function findBySlugForTenantResolution(string $slug): ?array
    {
        return $this->db->one(
            'SELECT s.*, ss.code AS status_code, ss.name AS status_name
               FROM schools s JOIN school_statuses ss ON ss.id = s.school_status_id
              WHERE s.slug = ? AND s.deleted_at IS NULL',
            [$slug],
        );
    }

    /** @return array<string, mixed>|null */
    public function findByIdAcrossSchoolsForPlatform(int $id): ?array
    {
        return $this->db->one('SELECT * FROM schools WHERE id = ? AND deleted_at IS NULL', [$id]);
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
        return $this->db->all(
            "SELECT s.* FROM schools s JOIN school_statuses ss ON ss.id = s.school_status_id
              WHERE s.deleted_at IS NULL AND ss.code IN ('trial', 'active') ORDER BY s.id",
        );
    }
}

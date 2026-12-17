<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\Paginator;

final class BranchRepository extends TenantRepository
{
    /** @param list<int>|null $branchIds */
    public function list(?array $branchIds, string $search, bool $deleted, int $page): Paginator
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'b.id');
        $where = 'b.school_id = ?' . ($deleted ? ' AND b.deleted_at IS NOT NULL' : ' AND b.deleted_at IS NULL') . $branchSql;
        $params = [$this->schoolId(), ...$branchParams];
        if ($search !== '') {
            $where .= ' AND (b.name LIKE ? OR b.town LIKE ?)';
            array_push($params, self::like($search), self::like($search));
        }
        return $this->paginate(
            "SELECT b.*,
                    (SELECT COUNT(*) FROM learners l WHERE l.school_id = b.school_id AND l.branch_id = b.id AND l.deleted_at IS NULL) AS learner_count
               FROM branches b WHERE {$where} ORDER BY b.name",
            "SELECT COUNT(*) FROM branches b WHERE {$where}",
            $params,
            $page,
        );
    }

    /** @return array<string, mixed>|null */
    public function find(int $id, bool $withDeleted = false): ?array
    {
        return $this->db->one(
            'SELECT b.*,
                    (SELECT COUNT(*) FROM learners l WHERE l.school_id = b.school_id AND l.branch_id = b.id AND l.deleted_at IS NULL) AS learner_count,
                    (SELECT COUNT(*) FROM instructors i WHERE i.school_id = b.school_id AND i.branch_id = b.id AND i.deleted_at IS NULL) AS instructor_count,
                    (SELECT COUNT(*) FROM vehicles v WHERE v.school_id = b.school_id AND v.branch_id = b.id AND v.deleted_at IS NULL) AS vehicle_count
               FROM branches b WHERE b.id = ? AND b.school_id = ?' . ($withDeleted ? '' : ' AND b.deleted_at IS NULL'),
            [$id, $this->schoolId()],
        );
    }

    /**
     * Live branches for selects, limited to a scope.
     *
     * @param list<int>|null $branchIds
     * @return list<array{value: int, label: string}>
     */
    public function options(?array $branchIds = null): array
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'id');
        $rows = $this->db->all(
            "SELECT id, name FROM branches WHERE school_id = ? AND deleted_at IS NULL AND is_active = 1{$branchSql} ORDER BY name",
            [$this->schoolId(), ...$branchParams],
        );
        return array_map(static fn (array $r): array => ['value' => (int) $r['id'], 'label' => (string) $r['name']], $rows);
    }

    public function countLive(): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM branches WHERE school_id = ? AND deleted_at IS NULL', [$this->schoolId()]);
    }

    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        return $this->insert('branches', ['school_id' => $this->schoolId()] + $values);
    }

    /** @param array<string, mixed> $values */
    public function createForNewSchool(int $schoolId, array $values): int
    {
        return $this->insert('branches', ['school_id' => $schoolId] + $values);
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $this->updateWhere('branches', $values, ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    public function softDelete(int $id): void
    {
        $this->updateWhere('branches', ['deleted_at' => $this->db->now()], ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    public function restore(int $id): void
    {
        $this->updateWhere('branches', ['deleted_at' => null], ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    public function hasActiveLearners(int $id): bool
    {
        return $this->db->value(
            'SELECT 1 FROM enrolments e JOIN enrolment_statuses s ON s.id = e.enrolment_status_id
              WHERE e.school_id = ? AND e.branch_id = ? AND e.deleted_at IS NULL AND s.code IN (\'active\', \'on_hold\') LIMIT 1',
            [$this->schoolId(), $id],
        ) !== null;
    }
}

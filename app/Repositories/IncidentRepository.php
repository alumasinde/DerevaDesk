<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\Paginator;

/** Accident and incident log. */
final class IncidentRepository extends TenantRepository
{
    private const SELECT = 'SELECT i.*, s.code AS severity_code, s.name AS severity_name,
                    v.plate, u.first_name AS instructor_first_name, u.last_name AS instructor_last_name,
                    l.learner_no, l.first_name, l.middle_name, l.last_name, b.name AS branch_name
               FROM incidents i
               JOIN incident_severities s ON s.id = i.incident_severity_id
               LEFT JOIN vehicles v ON v.id = i.vehicle_id
               LEFT JOIN instructors ins ON ins.id = i.instructor_id
               LEFT JOIN users u ON u.id = ins.user_id
               LEFT JOIN learners l ON l.id = i.learner_id
               JOIN branches b ON b.id = i.branch_id';

    /**
     * @param list<int>|null $branchIds
     */
    public function list(?array $branchIds, ?int $branchId, int $page): Paginator
    {
        $where = 'i.school_id = ? AND i.deleted_at IS NULL';
        $params = [$this->schoolId()];
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'i.branch_id');
        $where .= $branchSql;
        array_push($params, ...$branchParams);
        if ($branchId !== null) {
            $where .= ' AND i.branch_id = ?';
            $params[] = $branchId;
        }
        $perPage = 25;
        $offset = ($page - 1) * $perPage;
        return new Paginator(
            $this->db->all(self::SELECT . " WHERE {$where} ORDER BY i.occurred_on DESC, i.id DESC LIMIT {$perPage} OFFSET {$offset}", $params),
            (int) $this->db->value("SELECT COUNT(*) FROM incidents i WHERE {$where}", $params),
            $page,
            $perPage,
        );
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE i.id = ? AND i.school_id = ? AND i.deleted_at IS NULL', [$id, $this->schoolId()]);
    }

    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        return $this->insert('incidents', ['school_id' => $this->schoolId()] + $values);
    }

    public function markReported(int $id): void
    {
        $this->updateWhere('incidents', ['reported_to_ntsa' => 1], ['id' => $id, 'school_id' => $this->schoolId()]);
    }
}

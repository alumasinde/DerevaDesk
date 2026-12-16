<?php

declare(strict_types=1);

namespace App\Repositories;

/** Read-only figures for the dashboard tiles. */
final class DashboardRepository extends TenantRepository
{
    /** @param list<int>|null $branchIds */
    public function balancesOwed(?array $branchIds): string
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'e.branch_id');
        return (string) $this->db->value(
            "SELECT COALESCE(SUM(e.balance), 0) FROM enrolments e JOIN enrolment_statuses s ON s.id = e.enrolment_status_id
              WHERE e.school_id = ? AND e.deleted_at IS NULL AND e.balance > 0 AND s.code IN ('active', 'on_hold', 'completed'){$branchSql}",
            [$this->schoolId(), ...$branchParams],
        );
    }

    /** @param list<int>|null $branchIds */
    public function activeLearners(?array $branchIds): int
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'e.branch_id');
        return (int) $this->db->value(
            "SELECT COUNT(DISTINCT e.learner_id) FROM enrolments e JOIN enrolment_statuses s ON s.id = e.enrolment_status_id
              WHERE e.school_id = ? AND e.deleted_at IS NULL AND s.code = 'active'{$branchSql}",
            [$this->schoolId(), ...$branchParams],
        );
    }

    /** @param list<int>|null $branchIds @return list<array<string, mixed>> */
    public function topBalances(?array $branchIds, int $limit = 8): array
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'e.branch_id');
        return $this->db->all(
            "SELECT e.id, e.balance, l.id AS learner_id, l.learner_no, l.first_name, l.middle_name, l.last_name, c.name AS course_name
               FROM enrolments e JOIN learners l ON l.id = e.learner_id JOIN courses c ON c.id = e.course_id
               JOIN enrolment_statuses s ON s.id = e.enrolment_status_id
              WHERE e.school_id = ? AND e.deleted_at IS NULL AND l.deleted_at IS NULL AND e.balance > 0 AND s.code IN ('active', 'on_hold'){$branchSql}
              ORDER BY e.balance DESC LIMIT {$limit}",
            [$this->schoolId(), ...$branchParams],
        );
    }
}

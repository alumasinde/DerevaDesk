<?php

declare(strict_types=1);

namespace App\Repositories;

final class EnrolmentRepository extends TenantRepository
{
    private const SELECT = 'SELECT e.*, c.name AS course_name, c.licence_class_id, c.lessons AS course_lessons, lc.code AS class_code, es.code AS status_code, es.name AS status_name,
                    tr.name AS test_result_name, tr.code AS test_result_code, b.name AS branch_name,
                    l.learner_no, l.first_name, l.middle_name, l.last_name, l.phone,
                    l.provisional_licence_no, l.provisional_expires_on,
                    pp.payment_plan_type_id, ppt.code AS plan_code, ppt.name AS plan_name, pp.deposit, pp.instalment_amount, pp.instalment_count, pp.due_day
               FROM enrolments e
               JOIN courses c ON c.id = e.course_id
               JOIN licence_classes lc ON lc.id = c.licence_class_id
               JOIN enrolment_statuses es ON es.id = e.enrolment_status_id
               JOIN branches b ON b.id = e.branch_id
               JOIN learners l ON l.id = e.learner_id
               LEFT JOIN test_results tr ON tr.id = e.test_result_id
               LEFT JOIN payment_plans pp ON pp.enrolment_id = e.id AND pp.deleted_at IS NULL
               LEFT JOIN payment_plan_types ppt ON ppt.id = pp.payment_plan_type_id';

    /** @return list<array<string, mixed>> */
    public function forLearner(int $learnerId): array
    {
        return $this->db->all(self::SELECT . ' WHERE e.learner_id = ? AND e.school_id = ? AND e.deleted_at IS NULL ORDER BY e.starts_on DESC, e.id DESC', [$learnerId, $this->schoolId()]);
    }

    /** Learners on a course, newest first, for the course page. @return list<array<string, mixed>> */
    public function forCourse(int $courseId, int $limit = 10): array
    {
        $limit = max(1, min(50, $limit));
        return $this->db->all(self::SELECT . " WHERE e.course_id = ? AND e.school_id = ? AND e.deleted_at IS NULL ORDER BY e.starts_on DESC, e.id DESC LIMIT {$limit}", [$courseId, $this->schoolId()]);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE e.id = ? AND e.school_id = ? AND e.deleted_at IS NULL', [$id, $this->schoolId()]);
    }

    /**
     * Active enrolments whose learner matches the search (name, learner number or
     * phone), for picking who a lesson is for.
     *
     * @param list<int>|null $branchIds
     * @return list<array<string, mixed>>
     */
    public function searchActive(?array $branchIds, string $search, int $limit = 15): array
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'e.branch_id');
        $sql = self::SELECT . " WHERE e.school_id = ? AND e.deleted_at IS NULL AND l.deleted_at IS NULL AND es.code = 'active'{$branchSql}";
        $params = [$this->schoolId(), ...$branchParams];
        $search = trim($search);
        if ($search !== '') {
            $like = self::like($search);
            $digits = preg_replace('/\D+/', '', $search) ?? '';
            $sql .= " AND (CONCAT_WS(' ', l.first_name, l.middle_name, l.last_name) LIKE ? OR CONCAT_WS(' ', l.first_name, l.last_name) LIKE ? OR l.learner_no LIKE ?"
                . ($digits !== '' && strlen($digits) >= 3 ? ' OR l.phone LIKE ?' : '') . ')';
            array_push($params, $like, $like, $like);
            if ($digits !== '' && strlen($digits) >= 3) {
                $params[] = '%' . ltrim($digits, '0') . '%';
            }
        }
        $limit = max(1, min(50, $limit));
        return $this->db->all($sql . " ORDER BY l.first_name, l.last_name, e.id LIMIT {$limit}", $params);
    }

    /** Locks the row for a balance change; call inside a transaction. @return array<string, mixed>|null */
    public function lockForUpdate(int $id): ?array
    {
        return $this->db->one('SELECT * FROM enrolments WHERE id = ? AND school_id = ? AND deleted_at IS NULL FOR UPDATE', [$id, $this->schoolId()]);
    }

    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        return $this->insert('enrolments', ['school_id' => $this->schoolId()] + $values);
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $this->updateWhere('enrolments', $values, ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    /** Moves the stored balance by a DECIMAL amount (negative for a payment). */
    public function adjustBalance(int $id, string $delta): void
    {
        $this->db->run('UPDATE enrolments SET balance = balance + ?, updated_at = ? WHERE id = ? AND school_id = ?', [$delta, $this->db->now(), $id, $this->schoolId()]);
    }

    /**
     * Balance worked out from price, discount, payments kept (recorded or refunded)
     * and refunds given back (for checks).
     */
    public function computedBalance(int $id): string
    {
        return (string) $this->db->value(
            'SELECT e.price - e.discount
                    - COALESCE((SELECT SUM(p.amount) FROM payments p JOIN payment_statuses ps ON ps.id = p.payment_status_id
                                 WHERE p.enrolment_id = e.id AND p.school_id = e.school_id AND p.deleted_at IS NULL
                                   AND ps.code IN (\'recorded\', \'refunded\')), 0)
                    + COALESCE((SELECT SUM(r.amount) FROM payment_refunds r
                                 WHERE r.enrolment_id = e.id AND r.school_id = e.school_id AND r.deleted_at IS NULL), 0)
               FROM enrolments e WHERE e.id = ? AND e.school_id = ?',
            [$id, $this->schoolId()],
        );
    }

    /** @return list<array<string, mixed>> a learner's enrolments with their status, oldest first (for M-Pesa matching) */
    public function forMatching(int $learnerId): array
    {
        return $this->db->all(
            'SELECT e.id, e.branch_id, e.balance, e.starts_on, es.code AS status_code FROM enrolments e
               JOIN enrolment_statuses es ON es.id = e.enrolment_status_id
              WHERE e.learner_id = ? AND e.school_id = ? AND e.deleted_at IS NULL ORDER BY e.starts_on, e.id',
            [$learnerId, $this->schoolId()],
        );
    }

    /** @return list<array<string, mixed>> active enrolments that still owe money, with their plan and learner phone (for reminders) */
    public function owingWithPlan(): array
    {
        return $this->db->all(
            "SELECT e.id, e.branch_id, e.balance, e.price, e.discount, e.starts_on, l.id AS learner_id, l.first_name, l.phone, l.learner_no,
                    c.name AS course_name, ppt.code AS plan_code, pp.deposit, pp.instalment_amount, pp.instalment_count, pp.due_day
               FROM enrolments e
               JOIN enrolment_statuses es ON es.id = e.enrolment_status_id
               JOIN learners l ON l.id = e.learner_id AND l.deleted_at IS NULL
               JOIN courses c ON c.id = e.course_id
               LEFT JOIN payment_plans pp ON pp.enrolment_id = e.id AND pp.deleted_at IS NULL
               LEFT JOIN payment_plan_types ppt ON ppt.id = pp.payment_plan_type_id
              WHERE e.school_id = ? AND e.deleted_at IS NULL AND es.code = 'active' AND e.balance > 0
              ORDER BY e.id",
            [$this->schoolId()],
        );
    }

    public function softDelete(int $id): void
    {
        $this->updateWhere('enrolments', ['deleted_at' => $this->db->now()], ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    /**
     * Enrolments of every school whose stored balance differs from price, discount,
     * payments and refunds (nightly check). Cross-tenant by nature.
     *
     * @return list<array{id: int, school_id: int, balance: string, computed: string}>
     */
    public function mismatchedBalancesAcrossSchools(int $limit = 100): array
    {
        return $this->db->all(
            "SELECT x.id, x.school_id, x.balance, x.computed FROM (
                SELECT e.id, e.school_id, e.balance,
                       e.price - e.discount
                       - COALESCE((SELECT SUM(p.amount) FROM payments p JOIN payment_statuses ps ON ps.id = p.payment_status_id
                                    WHERE p.enrolment_id = e.id AND p.deleted_at IS NULL AND ps.code IN ('recorded', 'refunded')), 0)
                       + COALESCE((SELECT SUM(r.amount) FROM payment_refunds r WHERE r.enrolment_id = e.id AND r.deleted_at IS NULL), 0) AS computed
                  FROM enrolments e WHERE e.deleted_at IS NULL
             ) x WHERE x.balance <> x.computed ORDER BY x.id LIMIT " . max(1, $limit),
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Repositories;

final class EnrolmentRepository extends TenantRepository
{
    private const SELECT = 'SELECT e.*, c.name AS course_name, lc.code AS class_code, es.code AS status_code, es.name AS status_name,
                    tr.name AS test_result_name, b.name AS branch_name,
                    l.learner_no, l.first_name, l.middle_name, l.last_name, l.phone,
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

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE e.id = ? AND e.school_id = ? AND e.deleted_at IS NULL', [$id, $this->schoolId()]);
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

    /** Balance worked out from price, discount and recorded payments (for checks). */
    public function computedBalance(int $id): string
    {
        return (string) $this->db->value(
            'SELECT e.price - e.discount - COALESCE((SELECT SUM(p.amount) FROM payments p JOIN payment_statuses ps ON ps.id = p.payment_status_id
                                                       WHERE p.enrolment_id = e.id AND p.school_id = e.school_id AND p.deleted_at IS NULL AND ps.code = \'recorded\'), 0)
               FROM enrolments e WHERE e.id = ? AND e.school_id = ?',
            [$id, $this->schoolId()],
        );
    }

    public function softDelete(int $id): void
    {
        $this->updateWhere('enrolments', ['deleted_at' => $this->db->now()], ['id' => $id, 'school_id' => $this->schoolId()]);
    }
}

<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\Paginator;

final class PaymentRepository extends TenantRepository
{
    private const SELECT = 'SELECT p.*, pm.code AS method_code, pm.name AS method_name, ps.code AS status_code, ps.name AS status_name,
                    l.id AS learner_id, l.learner_no, l.first_name, l.middle_name, l.last_name, l.phone,
                    c.name AS course_name, b.name AS branch_name, e.balance AS enrolment_balance,
                    ru.first_name AS recorded_first_name, ru.last_name AS recorded_last_name, ft.name AS fee_type_name
               FROM payments p
               JOIN payment_methods pm ON pm.id = p.payment_method_id
               JOIN payment_statuses ps ON ps.id = p.payment_status_id
               LEFT JOIN payment_fee_types ft ON ft.id = p.fee_type_id
               JOIN enrolments e ON e.id = p.enrolment_id
               JOIN learners l ON l.id = e.learner_id
               JOIN courses c ON c.id = e.course_id
               JOIN branches b ON b.id = p.branch_id
               LEFT JOIN users ru ON ru.id = p.recorded_by_user_id';

    /**
     * @param list<int>|null $branchIds
     * @param array{q?: string, method?: int|null, from?: string|null, to?: string|null, branch?: int|null} $filters dates are UTC bounds
     */
    public function list(?array $branchIds, array $filters, int $page): Paginator
    {
        [$where, $params] = $this->where($branchIds, $filters);
        return $this->paginate(
            self::SELECT . " WHERE {$where} ORDER BY p.paid_at DESC, p.id DESC",
            "SELECT COUNT(*) FROM payments p JOIN enrolments e ON e.id = p.enrolment_id JOIN learners l ON l.id = e.learner_id WHERE {$where}",
            $params,
            $page,
        );
    }

    /**
     * Every payment the list filters match, for the CSV export.
     *
     * @param list<int>|null $branchIds
     * @param array{q?: string, method?: int|null, from?: string|null, to?: string|null, branch?: int|null} $filters
     * @return list<array<string, mixed>>
     */
    public function export(?array $branchIds, array $filters, int $limit): array
    {
        [$where, $params] = $this->where($branchIds, $filters);
        return $this->db->all(self::SELECT . " WHERE {$where} ORDER BY p.paid_at DESC, p.id DESC LIMIT " . max(1, $limit), $params);
    }

    /**
     * @param list<int>|null $branchIds
     * @param array<string, mixed> $filters
     * @return array{0: string, 1: list<mixed>}
     */
    private function where(?array $branchIds, array $filters): array
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'p.branch_id');
        $where = 'p.school_id = ? AND p.deleted_at IS NULL' . $branchSql;
        $params = [$this->schoolId(), ...$branchParams];
        $search = (string) ($filters['q'] ?? '');
        if ($search !== '') {
            $where .= ' AND (p.receipt_no LIKE ? OR p.reference LIKE ? OR l.learner_no LIKE ? OR l.first_name LIKE ? OR l.last_name LIKE ?)';
            array_push($params, ...array_fill(0, 5, self::like($search)));
        }
        if (($filters['method'] ?? null) !== null) {
            $where .= ' AND p.payment_method_id = ?';
            $params[] = $filters['method'];
        }
        if (($filters['branch'] ?? null) !== null) {
            $where .= ' AND p.branch_id = ?';
            $params[] = $filters['branch'];
        }
        if (($filters['from'] ?? null) !== null) {
            $where .= ' AND p.paid_at >= ?';
            $params[] = $filters['from'];
        }
        if (($filters['to'] ?? null) !== null) {
            $where .= ' AND p.paid_at < ?';
            $params[] = $filters['to'];
        }
        return [$where, $params];
    }

    /** @return list<array<string, mixed>> */
    public function forEnrolment(int $enrolmentId): array
    {
        return $this->db->all(self::SELECT . ' WHERE p.enrolment_id = ? AND p.school_id = ? AND p.deleted_at IS NULL ORDER BY p.paid_at DESC, p.id DESC', [$enrolmentId, $this->schoolId()]);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE p.id = ? AND p.school_id = ? AND p.deleted_at IS NULL', [$id, $this->schoolId()]);
    }

    /** @return array<string, mixed>|null */
    public function lockForUpdate(int $id): ?array
    {
        return $this->db->one('SELECT * FROM payments WHERE id = ? AND school_id = ? AND deleted_at IS NULL FOR UPDATE', [$id, $this->schoolId()]);
    }

    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        return $this->insert('payments', ['school_id' => $this->schoolId()] + $values);
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $this->updateWhere('payments', $values, ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    /**
     * Sum of recorded payments in a UTC time window.
     *
     * @param list<int>|null $branchIds
     */
    public function totalBetween(?array $branchIds, string $from, string $to): string
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'p.branch_id');
        return (string) $this->db->value(
            "SELECT COALESCE(SUM(p.amount), 0) FROM payments p JOIN payment_statuses ps ON ps.id = p.payment_status_id
              WHERE p.school_id = ? AND p.deleted_at IS NULL AND ps.code = 'recorded' AND p.paid_at >= ? AND p.paid_at < ?{$branchSql}",
            [$this->schoolId(), $from, $to, ...$branchParams],
        );
    }

    /** M-Pesa codes are unique across all schools (one transaction, one payment). */
    public function mpesaReceiptExists(string $receipt): bool
    {
        return $this->db->value('SELECT 1 FROM payments WHERE mpesa_receipt = ?', [$receipt]) !== null;
    }
}

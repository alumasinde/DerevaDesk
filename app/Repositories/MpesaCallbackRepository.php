<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\Paginator;

/** Raw Daraja callbacks and the review list of money that could not be placed. */
final class MpesaCallbackRepository extends TenantRepository
{
    private const SELECT = 'SELECT cb.*, ct.code AS type_code, ct.name AS type_name,
                    p.receipt_no AS payment_receipt_no, p.enrolment_id AS payment_enrolment_id,
                    ru.first_name AS reviewer_first_name, ru.last_name AS reviewer_last_name
               FROM mpesa_callbacks cb
               JOIN mpesa_callback_types ct ON ct.id = cb.mpesa_callback_type_id
               LEFT JOIN payments p ON p.id = cb.payment_id
               LEFT JOIN users ru ON ru.id = cb.reviewed_by_user_id';

    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        return $this->insert('mpesa_callbacks', ['school_id' => $this->schoolId()] + $values);
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $this->updateWhere('mpesa_callbacks', $values, ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE cb.id = ? AND cb.school_id = ? AND cb.deleted_at IS NULL', [$id, $this->schoolId()]);
    }

    /** @return array<string, mixed>|null */
    public function lockForUpdate(int $id): ?array
    {
        return $this->db->one(
            'SELECT cb.*, ct.code AS type_code FROM mpesa_callbacks cb JOIN mpesa_callback_types ct ON ct.id = cb.mpesa_callback_type_id
              WHERE cb.id = ? AND cb.school_id = ? AND cb.deleted_at IS NULL FOR UPDATE',
            [$id, $this->schoolId()],
        );
    }

    /** @return array<string, mixed>|null the callback that carried a payment */
    public function findByPayment(int $paymentId): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE cb.payment_id = ? AND cb.school_id = ? AND cb.deleted_at IS NULL ORDER BY cb.id LIMIT 1', [$paymentId, $this->schoolId()]);
    }

    /** True when an earlier callback with this receipt was already taken (matched, waiting or dismissed). */
    public function receiptSeenBefore(string $receipt, int $beforeId): bool
    {
        return $this->db->value(
            "SELECT 1 FROM mpesa_callbacks cb JOIN mpesa_callback_types ct ON ct.id = cb.mpesa_callback_type_id
              WHERE cb.school_id = ? AND cb.receipt = ? AND cb.id < ? AND cb.is_duplicate = 0 AND cb.processed_at IS NOT NULL
                AND ct.code IN ('stk', 'c2b_confirmation') AND cb.deleted_at IS NULL LIMIT 1",
            [$this->schoolId(), $receipt, $beforeId],
        ) !== null;
    }

    /**
     * Unprocessed money callbacks of every school, oldest first, for the matcher job.
     *
     * @return list<array{id: int, school_id: int}>
     */
    public function pendingAcrossSchools(int $limit, int $maxAttempts): array
    {
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'school_id' => (int) $r['school_id']], $this->db->all(
            "SELECT cb.id, cb.school_id FROM mpesa_callbacks cb JOIN mpesa_callback_types ct ON ct.id = cb.mpesa_callback_type_id
              WHERE cb.processed_at IS NULL AND cb.attempts < ? AND ct.code IN ('stk', 'c2b_confirmation') AND cb.deleted_at IS NULL
              ORDER BY cb.id LIMIT " . max(1, $limit),
            [$maxAttempts],
        ));
    }

    public function needsReviewCount(): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM mpesa_callbacks WHERE school_id = ? AND needs_review = 1 AND deleted_at IS NULL', [$this->schoolId()]);
    }

    /** @param array{view?: string, q?: string} $filters view: review (default), matched, dismissed, all */
    public function list(array $filters, int $page): Paginator
    {
        $where = "cb.school_id = ? AND cb.deleted_at IS NULL AND ct.code IN ('stk', 'c2b_confirmation')";
        $params = [$this->schoolId()];
        $where .= match ($filters['view'] ?? 'review') {
            'matched' => ' AND cb.is_matched = 1',
            'dismissed' => ' AND cb.is_matched = 0 AND cb.needs_review = 0 AND cb.reviewed_at IS NOT NULL',
            'all' => '',
            default => ' AND cb.needs_review = 1',
        };
        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $where .= ' AND (cb.receipt LIKE ? OR cb.account_ref LIKE ? OR cb.payer_name LIKE ? OR cb.phone LIKE ?)';
            array_push($params, ...array_fill(0, 4, self::like($search)));
        }
        return $this->paginate(
            self::SELECT . " WHERE {$where} ORDER BY cb.id DESC",
            "SELECT COUNT(*) FROM mpesa_callbacks cb JOIN mpesa_callback_types ct ON ct.id = cb.mpesa_callback_type_id WHERE {$where}",
            $params,
            $page,
        );
    }
}

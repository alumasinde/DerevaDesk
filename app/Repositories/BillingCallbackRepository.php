<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\Paginator;

/**
 * Raw Daraja callbacks to the platform's own shortcode and the STK pushes sent for invoices.
 * Platform-wide by nature (the money is the platform's), so the methods say AcrossSchools.
 */
final class BillingCallbackRepository extends Repository
{
    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        return $this->insert('billing_callbacks', $values);
    }

    /** @return list<array<string, mixed>> */
    public function unprocessedAcrossSchools(int $limit, int $maxAttempts): array
    {
        return $this->db->all(
            'SELECT c.*, t.code AS type_code FROM billing_callbacks c JOIN mpesa_callback_types t ON t.id = c.mpesa_callback_type_id
              WHERE c.processed_at IS NULL AND c.attempts < ? ORDER BY c.id LIMIT ' . max(1, $limit),
            [$maxAttempts],
        );
    }

    /** @return array<string, mixed>|null */
    public function findAcrossSchools(int $id): ?array
    {
        return $this->db->one(
            'SELECT c.*, t.code AS type_code, t.name AS type_name, i.invoice_no
               FROM billing_callbacks c JOIN mpesa_callback_types t ON t.id = c.mpesa_callback_type_id
               LEFT JOIN invoices i ON i.id = c.invoice_id
              WHERE c.id = ?',
            [$id],
        );
    }

    /** @param array<string, mixed> $values */
    public function updateAcrossSchools(int $id, array $values): void
    {
        $this->updateWhere('billing_callbacks', $values, ['id' => $id]);
    }

    /** Payments that came in: all money callbacks, or only those waiting for review. */
    public function listAcrossSchools(bool $reviewOnly, int $page): Paginator
    {
        $where = " WHERE t.code IN ('stk', 'c2b_confirmation') AND c.amount IS NOT NULL" . ($reviewOnly ? ' AND c.needs_review = 1' : '');
        return $this->paginate(
            'SELECT c.*, t.code AS type_code, t.name AS type_name, i.invoice_no, s.name AS school_name
               FROM billing_callbacks c JOIN mpesa_callback_types t ON t.id = c.mpesa_callback_type_id
               LEFT JOIN invoices i ON i.id = c.invoice_id LEFT JOIN schools s ON s.id = i.school_id' . $where . ' ORDER BY c.id DESC',
            'SELECT COUNT(*) FROM billing_callbacks c JOIN mpesa_callback_types t ON t.id = c.mpesa_callback_type_id' . $where,
            [],
            $page,
        );
    }

    public function countNeedsReviewAcrossSchools(): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM billing_callbacks WHERE needs_review = 1');
    }

    /** Callbacks not processed after the given UTC time (for health and the status page). */
    public function countStuckAcrossSchools(string $before): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM billing_callbacks WHERE processed_at IS NULL AND created_at < ?', [$before]);
    }

    /** @param array<string, mixed> $values */
    public function createStk(array $values): int
    {
        return $this->insert('billing_stk_requests', $values);
    }

    /** @return array<string, mixed>|null */
    public function stkByCheckoutAcrossSchools(string $checkoutRequestId): ?array
    {
        // Locked: the matcher reads and closes the request in one transaction.
        return $this->db->one('SELECT * FROM billing_stk_requests WHERE checkout_request_id = ? FOR UPDATE', [$checkoutRequestId]);
    }

    /** @return array<string, mixed>|null an STK request of the given school */
    public function stkForSchool(int $id, int $schoolId): ?array
    {
        return $this->db->one(
            'SELECT r.*, st.code AS status_code, st.name AS status_name FROM billing_stk_requests r
               JOIN mpesa_stk_statuses st ON st.id = r.mpesa_stk_status_id WHERE r.id = ? AND r.school_id = ?',
            [$id, $schoolId],
        );
    }

    /** @param array<string, mixed> $values */
    public function updateStkAcrossSchools(int $id, array $values): void
    {
        $this->updateWhere('billing_stk_requests', $values, ['id' => $id]);
    }

    public function expirePendingStkAcrossSchools(string $cutoff, int $pendingId, int $failedId): int
    {
        return $this->db->run(
            "UPDATE billing_stk_requests SET mpesa_stk_status_id = ?, result_desc = 'No answer from M-Pesa in time', completed_at = ?, updated_at = ?
              WHERE mpesa_stk_status_id = ? AND created_at < ?",
            [$failedId, $this->db->now(), $this->db->now(), $pendingId, $cutoff],
        )->rowCount();
    }

    /** @return list<array<string, mixed>> the latest STK pushes for one invoice of a school */
    public function stkForInvoice(int $invoiceId, int $schoolId): array
    {
        return $this->db->all(
            'SELECT r.*, st.code AS status_code, st.name AS status_name FROM billing_stk_requests r
               JOIN mpesa_stk_statuses st ON st.id = r.mpesa_stk_status_id
              WHERE r.invoice_id = ? AND r.school_id = ? ORDER BY r.id DESC LIMIT 5',
            [$invoiceId, $schoolId],
        );
    }
}

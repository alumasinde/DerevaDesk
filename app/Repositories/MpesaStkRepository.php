<?php

declare(strict_types=1);

namespace App\Repositories;

/** STK push requests sent from an enrolment. */
final class MpesaStkRepository extends TenantRepository
{
    private const SELECT = 'SELECT r.*, s.code AS status_code, s.name AS status_name
               FROM mpesa_stk_requests r JOIN mpesa_stk_statuses s ON s.id = r.mpesa_stk_status_id';

    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        return $this->insert('mpesa_stk_requests', ['school_id' => $this->schoolId()] + $values);
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $this->updateWhere('mpesa_stk_requests', $values, ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE r.id = ? AND r.school_id = ? AND r.deleted_at IS NULL', [$id, $this->schoolId()]);
    }

    /** @return array<string, mixed>|null */
    public function lockByCheckoutId(string $checkoutRequestId): ?array
    {
        return $this->db->one(
            self::SELECT . ' WHERE r.checkout_request_id = ? AND r.school_id = ? AND r.deleted_at IS NULL FOR UPDATE',
            [$checkoutRequestId, $this->schoolId()],
        );
    }

    /** @return list<array<string, mixed>> */
    public function recentForEnrolment(int $enrolmentId, int $limit = 5): array
    {
        return $this->db->all(self::SELECT . ' WHERE r.enrolment_id = ? AND r.school_id = ? AND r.deleted_at IS NULL ORDER BY r.id DESC LIMIT ' . max(1, $limit), [$enrolmentId, $this->schoolId()]);
    }

    /** Pending requests older than the cutoff (UTC) are marked as not paid. Returns how many. */
    public function expirePendingAcrossSchools(string $cutoff, int $pendingId, int $failedId): int
    {
        return $this->db->run(
            "UPDATE mpesa_stk_requests SET mpesa_stk_status_id = ?, result_desc = 'No answer from M-Pesa in time', completed_at = ?, updated_at = ?
              WHERE mpesa_stk_status_id = ? AND created_at < ? AND deleted_at IS NULL",
            [$failedId, $this->db->now(), $this->db->now(), $pendingId, $cutoff],
        )->rowCount();
    }
}

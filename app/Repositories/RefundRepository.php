<?php

declare(strict_types=1);

namespace App\Repositories;

final class RefundRepository extends TenantRepository
{
    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        return $this->insert('payment_refunds', ['school_id' => $this->schoolId()] + $values);
    }

    /** @return list<array<string, mixed>> */
    public function forPayment(int $paymentId): array
    {
        return $this->db->all(
            'SELECT r.*, rm.name AS method_name, u.first_name AS refunded_first_name, u.last_name AS refunded_last_name
               FROM payment_refunds r JOIN refund_methods rm ON rm.id = r.refund_method_id
               LEFT JOIN users u ON u.id = r.refunded_by_user_id
              WHERE r.payment_id = ? AND r.school_id = ? AND r.deleted_at IS NULL ORDER BY r.refunded_at, r.id',
            [$paymentId, $this->schoolId()],
        );
    }

    public function totalForPayment(int $paymentId): string
    {
        return (string) $this->db->value('SELECT COALESCE(SUM(amount), 0) FROM payment_refunds WHERE payment_id = ? AND school_id = ? AND deleted_at IS NULL', [$paymentId, $this->schoolId()]);
    }
}

<?php

declare(strict_types=1);

namespace App\Repositories;

final class PaymentPlanRepository extends TenantRepository
{
    /** @return array<string, mixed>|null */
    public function forEnrolment(int $enrolmentId): ?array
    {
        return $this->db->one(
            'SELECT pp.*, t.code AS plan_code, t.name AS plan_name FROM payment_plans pp JOIN payment_plan_types t ON t.id = pp.payment_plan_type_id
              WHERE pp.enrolment_id = ? AND pp.school_id = ? AND pp.deleted_at IS NULL',
            [$enrolmentId, $this->schoolId()],
        );
    }

    /** @param array<string, mixed> $values */
    public function save(int $enrolmentId, array $values): void
    {
        $existing = $this->db->value('SELECT id FROM payment_plans WHERE enrolment_id = ? AND school_id = ?', [$enrolmentId, $this->schoolId()]);
        if ($existing === null) {
            $this->insert('payment_plans', ['school_id' => $this->schoolId(), 'enrolment_id' => $enrolmentId] + $values);
        } else {
            $this->updateWhere('payment_plans', $values + ['deleted_at' => null], ['id' => (int) $existing, 'school_id' => $this->schoolId()]);
        }
    }
}

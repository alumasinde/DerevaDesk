<?php

declare(strict_types=1);

namespace App\Repositories;

/** Subscription plans. Not tenant data: schools read them, platform staff edit them. */
final class PlanRepository extends Repository
{
    /** @return list<array<string, mixed>> */
    public function all(bool $activeOnly = true): array
    {
        return $this->db->all(
            'SELECT p.*, (SELECT COUNT(*) FROM schools s WHERE s.plan_id = p.id AND s.deleted_at IS NULL) AS school_count
               FROM plans p WHERE p.deleted_at IS NULL' . ($activeOnly ? ' AND p.is_active = 1' : '') . ' ORDER BY p.sort_order, p.price_per_branch, p.id',
        );
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->one('SELECT * FROM plans WHERE id = ? AND deleted_at IS NULL', [$id]);
    }

    /** @return array<string, mixed>|null */
    public function findByCode(string $code): ?array
    {
        return $this->db->one('SELECT * FROM plans WHERE code = ? AND deleted_at IS NULL', [$code]);
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $this->updateWhere('plans', $values, ['id' => $id]);
    }
}

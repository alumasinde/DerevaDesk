<?php

declare(strict_types=1);

namespace App\Repositories;

/** Per-school running numbers. Must be called inside a transaction (row lock). */
final class CounterRepository extends TenantRepository
{
    public function next(string $key): int
    {
        $schoolId = $this->schoolId();
        $this->db->run(
            'INSERT INTO school_counters (school_id, counter_key, next_value, created_at, updated_at)
             SELECT ?, ?, 1, ?, ? FROM DUAL
              WHERE NOT EXISTS (SELECT 1 FROM school_counters WHERE school_id = ? AND counter_key = ?)',
            [$schoolId, $key, $this->db->now(), $this->db->now(), $schoolId, $key],
        );
        $value = (int) $this->db->value('SELECT next_value FROM school_counters WHERE school_id = ? AND counter_key = ? FOR UPDATE', [$schoolId, $key]);
        $this->db->run('UPDATE school_counters SET next_value = next_value + 1, updated_at = ? WHERE school_id = ? AND counter_key = ?', [$this->db->now(), $schoolId, $key]);
        return $value;
    }
}

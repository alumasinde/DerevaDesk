<?php

declare(strict_types=1);

namespace App\Repositories;

/** Public sign-ups waiting for their SMS code. No school yet, so nothing here is tenant data. */
final class SignupRepository extends Repository
{
    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        return $this->insert('signups', $values);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->one('SELECT * FROM signups WHERE id = ?', [$id]);
    }

    /** @return array<string, mixed>|null the row, locked for the rest of the transaction */
    public function lock(int $id): ?array
    {
        return $this->db->one('SELECT * FROM signups WHERE id = ? FOR UPDATE', [$id]);
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $this->updateWhere('signups', $values, ['id' => $id]);
    }

    /** Codes sent to a phone, or from an address, since a time (UTC). */
    public function codesSince(string $column, string $value, string $since): int
    {
        if (!in_array($column, ['phone', 'ip'], true)) {
            throw new \InvalidArgumentException('Unknown column.');
        }
        return (int) $this->db->value(
            "SELECT COALESCE(SUM(codes_sent), 0) FROM signups WHERE {$column} = ? AND created_at >= ?",
            [$value, $since],
        );
    }

    /** Clears unfinished sign-ups older than a time, so owners' details are not kept. */
    public function pruneUnfinished(string $before): int
    {
        return $this->db->run('DELETE FROM signups WHERE completed_at IS NULL AND created_at < ?', [$before])->rowCount();
    }

    /** Sign-ups since a time, for the platform overview. @return array{started: int, completed: int} */
    public function countsSince(string $since): array
    {
        $row = $this->db->one(
            'SELECT COUNT(*) AS started, SUM(completed_at IS NOT NULL) AS completed FROM signups WHERE created_at >= ?',
            [$since],
        );
        return ['started' => (int) ($row['started'] ?? 0), 'completed' => (int) ($row['completed'] ?? 0)];
    }
}

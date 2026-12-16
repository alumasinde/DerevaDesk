<?php

declare(strict_types=1);

namespace App\Repositories;

/** Counters for rate limits (login and public forms). Not tenant data. */
final class RateLimitRepository extends Repository
{
    /** Hits currently counted for the key (0 when expired). */
    public function hits(string $key): int
    {
        $row = $this->db->one('SELECT hits, expires_at FROM rate_limits WHERE rate_key = ?', [$key]);
        if ($row === null || (string) $row['expires_at'] <= $this->db->now()) {
            return 0;
        }
        return (int) $row['hits'];
    }

    /** Counts one hit and returns the new total within the window. */
    public function hit(string $key, int $decaySeconds): int
    {
        $now = $this->db->now();
        $expires = gmdate('Y-m-d H:i:s', time() + $decaySeconds);
        return $this->db->transaction(function () use ($key, $now, $expires): int {
            $row = $this->db->one('SELECT hits, expires_at FROM rate_limits WHERE rate_key = ? FOR UPDATE', [$key]);
            if ($row === null) {
                // Two first hits at once: the second one counts on the row the first made.
                $this->db->run(
                    'INSERT INTO rate_limits (rate_key, hits, expires_at, created_at, updated_at) VALUES (?, 1, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE hits = hits + 1, updated_at = VALUES(updated_at)',
                    [$key, $expires, $now, $now],
                );
                return (int) $this->db->value('SELECT hits FROM rate_limits WHERE rate_key = ?', [$key]);
            }
            if ((string) $row['expires_at'] <= $now) {
                $this->db->run('UPDATE rate_limits SET hits = 1, expires_at = ?, updated_at = ? WHERE rate_key = ?', [$expires, $now, $key]);
                return 1;
            }
            $this->db->run('UPDATE rate_limits SET hits = hits + 1, updated_at = ? WHERE rate_key = ?', [$now, $key]);
            return (int) $row['hits'] + 1;
        });
    }

    public function clear(string $key): void
    {
        $this->db->run('DELETE FROM rate_limits WHERE rate_key = ?', [$key]);
    }
}

<?php

declare(strict_types=1);

namespace App\Repositories;

/** When each background job last ran. Not tenant data: jobs cover every school. */
final class JobRunRepository extends Repository
{
    /** @return array<string, array<string, mixed>> keyed by job name */
    public function all(): array
    {
        $rows = $this->db->all('SELECT * FROM job_runs ORDER BY job');
        return array_column($rows, null, 'job');
    }

    public function started(string $job): void
    {
        $now = $this->db->now();
        if ($this->db->value('SELECT id FROM job_runs WHERE job = ?', [$job]) === null) {
            $this->insert('job_runs', ['job' => $job, 'last_started_at' => $now, 'runs' => 1]);
            return;
        }
        $this->db->run('UPDATE job_runs SET last_started_at = ?, runs = runs + 1, updated_at = ? WHERE job = ?', [$now, $now, $job]);
    }

    public function finished(string $job, bool $ok, ?string $summary, ?string $error): void
    {
        $this->db->run(
            'UPDATE job_runs SET last_finished_at = ?, last_ok = ?, last_summary = ?, last_error = ?, updated_at = ? WHERE job = ?',
            [$this->db->now(), $ok, $summary === null ? null : mb_substr($summary, 0, 255), $error === null ? null : mb_substr($error, 0, 255), $this->db->now(), $job],
        );
    }
}

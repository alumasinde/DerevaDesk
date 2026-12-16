<?php

declare(strict_types=1);

namespace App\Repositories;

/** What the current school has set up so far, for the set-up checklist. */
final class SetupRepository extends TenantRepository
{
    private const TABLES = ['courses', 'vehicles', 'instructors', 'learners', 'mpesa_credentials'];

    /** @return array<string, bool> table => has at least one live row */
    public function done(): array
    {
        $done = [];
        foreach (self::TABLES as $table) {
            $extra = $table === 'mpesa_credentials' ? ' AND is_active = 1' : '';
            $done[$table] = (bool) $this->db->value(
                "SELECT EXISTS (SELECT 1 FROM {$table} WHERE school_id = ? AND deleted_at IS NULL{$extra})",
                [$this->schoolId()],
            );
        }
        return $done;
    }

    public function completedAt(): ?string
    {
        $value = $this->db->value('SELECT setup_completed_at FROM schools WHERE id = ?', [$this->schoolId()]);
        return $value === null ? null : (string) $value;
    }

    public function schoolIdForAudit(): int
    {
        return $this->schoolId();
    }

    public function markCompleted(?string $at): void
    {
        $this->db->run('UPDATE schools SET setup_completed_at = ?, updated_at = ? WHERE id = ?', [$at, $this->db->now(), $this->schoolId()]);
    }
}

<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\Paginator;

final class AuditRepository extends TenantRepository
{
    /** @param array<string, mixed> $values */
    public function record(array $values): void
    {
        $this->insert('audit_log', $values);
    }

    public function list(string $subjectType, int $page): Paginator
    {
        $where = 'a.school_id = ?';
        $params = [$this->schoolId()];
        if ($subjectType !== '') {
            $where .= ' AND a.subject_type = ?';
            $params[] = $subjectType;
        }
        return $this->paginate(
            "SELECT a.*, aa.name AS action_name, u.first_name, u.middle_name, u.last_name
               FROM audit_log a
               JOIN audit_actions aa ON aa.id = a.audit_action_id
               LEFT JOIN users u ON u.id = a.user_id
              WHERE {$where}
              ORDER BY a.at DESC, a.id DESC",
            "SELECT COUNT(*) FROM audit_log a WHERE {$where}",
            $params,
            $page,
            50,
        );
    }

    /** @return list<string> */
    public function subjectTypes(): array
    {
        return array_column($this->db->all('SELECT DISTINCT subject_type FROM audit_log WHERE school_id = ? ORDER BY subject_type', [$this->schoolId()]), 'subject_type');
    }
}

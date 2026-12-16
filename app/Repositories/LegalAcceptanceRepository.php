<?php

declare(strict_types=1);

namespace App\Repositories;

/** Which version of the terms and privacy policy each school accepted, and who accepted it. Rows are never changed. */
final class LegalAcceptanceRepository extends Repository
{
    /** @param array<string, mixed> $values school_id, user_id, legal_document_type_id, version, accepted_at, ip */
    public function create(array $values): int
    {
        return $this->insert('legal_acceptances', $values);
    }

    /** @return array<string, string> document code => the newest version the school accepted */
    public function latestForSchool(int $schoolId): array
    {
        $rows = $this->db->all(
            'SELECT t.code, a.version FROM legal_acceptances a
               JOIN legal_document_types t ON t.id = a.legal_document_type_id
              WHERE a.school_id = ? ORDER BY a.accepted_at, a.id',
            [$schoolId],
        );
        $latest = [];
        foreach ($rows as $row) {
            $latest[(string) $row['code']] = (string) $row['version'];
        }
        return $latest;
    }

    /** @return list<array<string, mixed>> every acceptance for a school, newest first, with who accepted */
    public function forSchool(int $schoolId): array
    {
        return $this->db->all(
            'SELECT a.version, a.accepted_at, t.code, t.name AS document_name, u.first_name, u.middle_name, u.last_name
               FROM legal_acceptances a
               JOIN legal_document_types t ON t.id = a.legal_document_type_id
               JOIN users u ON u.id = a.user_id
              WHERE a.school_id = ? ORDER BY a.accepted_at DESC, a.id DESC',
            [$schoolId],
        );
    }
}

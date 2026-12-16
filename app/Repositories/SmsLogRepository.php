<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\Paginator;

/** Every SMS a school sends or tries to send, with its cost. */
final class SmsLogRepository extends TenantRepository
{
    private const SELECT = 'SELECT s.*, st.code AS type_code, st.name AS type_name, ss.code AS status_code, ss.name AS status_name
               FROM sms_log s JOIN sms_types st ON st.id = s.sms_type_id JOIN sms_statuses ss ON ss.id = s.sms_status_id';

    /** Queues a message once per dedupe key. Returns the new id, or null when that key was already queued. @param array<string, mixed> $values */
    public function queue(array $values): ?int
    {
        $key = $values['dedupe_key'] ?? null;
        if ($key !== null && $this->db->value('SELECT 1 FROM sms_log WHERE school_id = ? AND dedupe_key = ?', [$this->schoolId(), $key]) !== null) {
            return null;
        }
        return $this->insert('sms_log', ['school_id' => $this->schoolId()] + $values);
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $this->updateWhere('sms_log', $values, ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    /**
     * Takes a queued message for one send attempt. Only one caller wins: the attempts
     * count must still be what that caller read, so the queue job and an inline send
     * can never both send the same message.
     */
    public function claim(int $id, int $attemptsSeen, int $queuedStatusId): bool
    {
        return $this->db->run(
            'UPDATE sms_log SET attempts = attempts + 1, updated_at = ? WHERE id = ? AND school_id = ? AND sms_status_id = ? AND attempts = ?',
            [gmdate('Y-m-d H:i:s'), $id, $this->schoolId(), $queuedStatusId, $attemptsSeen],
        )->rowCount() === 1;
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE s.id = ? AND s.school_id = ? AND s.deleted_at IS NULL', [$id, $this->schoolId()]);
    }

    /**
     * Queued messages of every school, oldest first, for the SMS job.
     *
     * @return list<array{id: int, school_id: int}>
     */
    public function queuedAcrossSchools(int $limit, int $maxAttempts): array
    {
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'school_id' => (int) $r['school_id']], $this->db->all(
            "SELECT s.id, s.school_id FROM sms_log s JOIN sms_statuses ss ON ss.id = s.sms_status_id
               JOIN sms_types st ON st.id = s.sms_type_id
               JOIN schools sc ON sc.id = s.school_id JOIN school_statuses scs ON scs.id = sc.school_status_id
              WHERE ss.code = 'queued' AND s.attempts < ? AND s.deleted_at IS NULL
                AND (scs.code IN ('trial', 'active') OR (st.code = 'billing' AND scs.code = 'suspended'))
              ORDER BY s.id LIMIT " . max(1, $limit),
            [$maxAttempts],
        ));
    }

    /** @param array{q?: string, type?: int|null, status?: int|null} $filters */
    public function list(array $filters, int $page): Paginator
    {
        $where = 's.school_id = ? AND s.deleted_at IS NULL';
        $params = [$this->schoolId()];
        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $where .= ' AND (s.phone LIKE ? OR s.message LIKE ?)';
            array_push($params, self::like($search), self::like($search));
        }
        foreach (['type' => 's.sms_type_id', 'status' => 's.sms_status_id'] as $key => $column) {
            if (($filters[$key] ?? null) !== null) {
                $where .= " AND {$column} = ?";
                $params[] = $filters[$key];
            }
        }
        return $this->paginate(self::SELECT . " WHERE {$where} ORDER BY s.id DESC", "SELECT COUNT(*) FROM sms_log s WHERE {$where}", $params, $page);
    }

    /** @return array{count: int, cost: string} messages sent and their cost in a UTC window */
    public function totalsBetween(string $from, string $to): array
    {
        $row = $this->db->one(
            "SELECT COUNT(*) AS n, COALESCE(SUM(s.cost), 0) AS cost FROM sms_log s JOIN sms_statuses ss ON ss.id = s.sms_status_id
              WHERE s.school_id = ? AND s.deleted_at IS NULL AND ss.code IN ('sent', 'delivered') AND s.sent_at >= ? AND s.sent_at < ?",
            [$this->schoolId(), $from, $to],
        ) ?? ['n' => 0, 'cost' => '0'];
        return ['count' => (int) $row['n'], 'cost' => (string) $row['cost']];
    }

    /** @return list<array<string, mixed>> */
    public function forSubject(string $type, int $id): array
    {
        return $this->db->all(self::SELECT . ' WHERE s.school_id = ? AND s.subject_type = ? AND s.subject_id = ? AND s.deleted_at IS NULL ORDER BY s.id DESC', [$this->schoolId(), $type, $id]);
    }
}

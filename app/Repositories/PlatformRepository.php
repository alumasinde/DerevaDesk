<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\Paginator;

/**
 * Reads and writes for the platform portal that are not one school's data seen from inside:
 * support notes, platform staff, health counts across every school, and the platform audit log.
 */
final class PlatformRepository extends Repository
{
    /** @return list<array<string, mixed>> */
    public function notes(int $schoolId): array
    {
        return $this->db->all(
            'SELECT n.*, u.first_name, u.middle_name, u.last_name FROM support_notes n LEFT JOIN users u ON u.id = n.created_by_user_id
              WHERE n.school_id = ? AND n.deleted_at IS NULL ORDER BY n.created_at DESC, n.id DESC',
            [$schoolId],
        );
    }

    /** @param array<string, mixed> $values */
    public function addNote(array $values): int
    {
        return $this->insert('support_notes', $values);
    }

    /** @return array<string, mixed>|null */
    public function note(int $id): ?array
    {
        return $this->db->one('SELECT * FROM support_notes WHERE id = ? AND deleted_at IS NULL', [$id]);
    }

    public function deleteNote(int $id): void
    {
        $this->updateWhere('support_notes', ['deleted_at' => $this->db->now()], ['id' => $id]);
    }

    /** @return int|null the id of a platform role template */
    public function platformRoleId(string $templateCode): ?int
    {
        $id = $this->db->value('SELECT id FROM roles WHERE school_id IS NULL AND is_platform = 1 AND template_code = ? AND deleted_at IS NULL', [$templateCode]);
        return $id === null ? null : (int) $id;
    }

    /** @param array<string, mixed> $values */
    public function createPlatformUser(array $values, int $roleId): int
    {
        $userId = $this->insert('users', ['school_id' => null] + $values);
        $this->insert('user_roles', ['school_id' => null, 'user_id' => $userId, 'role_id' => $roleId, 'branch_id' => null, 'granted_at' => $this->db->now()]);
        return $userId;
    }

    /** @return array<string, int> sms status code => messages in the window */
    public function smsCounts(string $since): array
    {
        $rows = $this->db->all(
            'SELECT ss.code, COUNT(l.id) AS n FROM sms_statuses ss LEFT JOIN sms_log l ON l.sms_status_id = ss.id AND l.created_at >= ? AND l.deleted_at IS NULL GROUP BY ss.code',
            [$since],
        );
        return array_combine(array_column($rows, 'code'), array_map('intval', array_column($rows, 'n')));
    }

    /** Queued SMS older than the time: messages the queue job has not sent. */
    public function smsStuck(string $before): int
    {
        return (int) $this->db->value(
            "SELECT COUNT(*) FROM sms_log l JOIN sms_statuses ss ON ss.id = l.sms_status_id WHERE ss.code = 'queued' AND l.created_at < ? AND l.deleted_at IS NULL",
            [$before],
        );
    }

    /** School fee callbacks saved but not processed by the time. */
    public function schoolCallbacksStuck(string $before): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM mpesa_callbacks WHERE processed_at IS NULL AND created_at < ? AND deleted_at IS NULL', [$before]);
    }

    /** Callbacks received (school and platform) since the time. */
    public function callbacksSince(string $since): int
    {
        return (int) $this->db->value('SELECT (SELECT COUNT(*) FROM mpesa_callbacks WHERE created_at >= ?) + (SELECT COUNT(*) FROM billing_callbacks WHERE created_at >= ?)', [$since, $since]);
    }

    /** The platform's own audit log (rows with no school), newest first. */
    public function audit(int $page): Paginator
    {
        return $this->paginate(
            'SELECT a.*, aa.name AS action_name, u.first_name, u.middle_name, u.last_name
               FROM audit_log a JOIN audit_actions aa ON aa.id = a.audit_action_id LEFT JOIN users u ON u.id = a.user_id
              WHERE a.school_id IS NULL ORDER BY a.at DESC, a.id DESC',
            'SELECT COUNT(*) FROM audit_log WHERE school_id IS NULL',
            [],
            $page,
            50,
        );
    }
}

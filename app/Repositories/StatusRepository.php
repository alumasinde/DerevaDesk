<?php

declare(strict_types=1);

namespace App\Repositories;

/** Readings and incidents for the public status page. Platform data: no school. */
final class StatusRepository extends Repository
{
    private const RANK = "CASE l.code WHEN 'down' THEN 2 WHEN 'degraded' THEN 1 ELSE 0 END";

    public function addSample(int $componentId, int $levelId, string $at): void
    {
        $this->insert('status_samples', ['status_component_id' => $componentId, 'status_level_id' => $levelId, 'sampled_at' => $at]);
    }

    public function lastSampleAt(): ?string
    {
        $value = $this->db->value('SELECT MAX(sampled_at) FROM status_samples');
        return $value === null ? null : (string) $value;
    }

    public function pruneSamples(string $before): int
    {
        return $this->db->run('DELETE FROM status_samples WHERE sampled_at < ?', [$before])->rowCount();
    }

    /**
     * Readings grouped by part and hour (UTC): worst level, readings, readings not down.
     *
     * @return list<array{component: string, hour: string, worst: int, total: int, up: int}>
     */
    public function hourly(string $since): array
    {
        $rows = $this->db->all(
            'SELECT c.code AS component, DATE_FORMAT(s.sampled_at, \'%Y-%m-%d %H:00:00\') AS hour,
                    MAX(' . self::RANK . ') AS worst, COUNT(*) AS total, SUM(l.code <> \'down\') AS up
               FROM status_samples s
               JOIN status_components c ON c.id = s.status_component_id
               JOIN status_levels l ON l.id = s.status_level_id
              WHERE s.sampled_at >= ?
              GROUP BY c.code, DATE_FORMAT(s.sampled_at, \'%Y-%m-%d %H:00:00\')
              ORDER BY hour',
            [$since],
        );
        return array_map(static fn (array $r): array => [
            'component' => (string) $r['component'],
            'hour' => (string) $r['hour'],
            'worst' => (int) $r['worst'],
            'total' => (int) $r['total'],
            'up' => (int) $r['up'],
        ], $rows);
    }

    private const INCIDENT_SELECT = 'SELECT i.*, c.code AS component_code, c.name AS component_name, l.code AS level_code, l.name AS level_name,
            st.code AS state_code, st.name AS state_name
       FROM status_incidents i
       LEFT JOIN status_components c ON c.id = i.status_component_id
       JOIN status_levels l ON l.id = i.status_level_id
       JOIN status_incident_states st ON st.id = i.status_incident_state_id';

    /** Open incidents, then those resolved since a time. @return list<array<string, mixed>> */
    public function incidents(string $resolvedSince): array
    {
        return $this->db->all(
            self::INCIDENT_SELECT . ' WHERE i.deleted_at IS NULL AND (i.resolved_at IS NULL OR i.resolved_at >= ?)
              ORDER BY i.resolved_at IS NULL DESC, i.started_at DESC',
            [$resolvedSince],
        );
    }

    /** Every incident, newest first, for the platform portal. */
    public function page(int $page): \App\Support\Paginator
    {
        return $this->paginate(
            self::INCIDENT_SELECT . ' WHERE i.deleted_at IS NULL ORDER BY i.resolved_at IS NULL DESC, i.started_at DESC',
            'SELECT COUNT(*) FROM status_incidents WHERE deleted_at IS NULL',
            [],
            $page,
        );
    }

    /** @return array<string, mixed>|null */
    public function incident(int $id): ?array
    {
        return $this->db->one(self::INCIDENT_SELECT . ' WHERE i.id = ? AND i.deleted_at IS NULL', [$id]);
    }

    /** @param array<string, mixed> $values */
    public function createIncident(array $values): int
    {
        return $this->insert('status_incidents', $values);
    }

    /** @param array<string, mixed> $values */
    public function updateIncident(int $id, array $values): void
    {
        $this->updateWhere('status_incidents', $values, ['id' => $id]);
    }

    public function deleteIncident(int $id): void
    {
        $this->updateWhere('status_incidents', ['deleted_at' => $this->db->now()], ['id' => $id]);
    }
}

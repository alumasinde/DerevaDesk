<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\HttpException;
use App\Repositories\LookupRepository;
use App\Repositories\StatusRepository;
use App\Support\LocalTime;
use App\Support\Validator;

/**
 * The public status page: how the app, M-Pesa callbacks and SMS sending are doing now
 * (the live health checks, made worse by any open incident), uptime over the last 30 days
 * from the status job's readings, and incidents posted by platform staff.
 * See docs/14-self-serve-and-billing.md.
 */
final class StatusService
{
    public const DAYS = 30;
    public const KEEP_DAYS = 90;
    public const RESOLVED_SHOWN_DAYS = 14;
    private const RANKS = ['ok' => 0, 'degraded' => 1, 'down' => 2];
    private const LEVELS = [0 => 'ok', 1 => 'degraded', 2 => 'down'];

    public function __construct(
        private readonly HealthService $health,
        private readonly StatusRepository $status,
        private readonly LookupRepository $lookups,
        private readonly LocalTime $time,
        private readonly Auth $auth,
        private readonly AuditService $audit,
    ) {
    }

    /** @return array<string, array{code: string, name: string, description: string}> */
    private function components(): array
    {
        $out = [];
        foreach ($this->lookups->all('status_components') as $row) {
            if ((int) $row['is_active'] === 1) {
                $out[(string) $row['code']] = ['code' => (string) $row['code'], 'name' => (string) $row['name'], 'description' => (string) ($row['description'] ?? '')];
            }
        }
        return $out;
    }

    /** @return array<string, string> level code => name */
    public function levelNames(): array
    {
        return array_column($this->lookups->all('status_levels'), 'name', 'code');
    }

    /**
     * Everything the status page shows.
     *
     * @return array{overall: string, components: list<array<string, mixed>>, incidents: list<array<string, mixed>>, days: list<string>, checked_at: string}
     */
    public function page(?int $now = null): array
    {
        $now ??= time();
        $live = $this->health->components($now);
        $incidents = $this->status->incidents(gmdate('Y-m-d H:i:s', $now - self::RESOLVED_SHOWN_DAYS * 86400));
        $names = $this->levelNames();
        [$history, $days] = $this->history($now);

        $components = [];
        $overall = 0;
        foreach ($this->components() as $code => $component) {
            $rank = self::RANKS[$live[$code]['level'] ?? 'ok'] ?? 0;
            $detail = $live[$code]['detail'] ?? '';
            foreach ($incidents as $incident) {
                $open = $incident['resolved_at'] === null;
                $applies = $incident['component_code'] === null || $incident['component_code'] === $code;
                if ($open && $applies && (self::RANKS[$incident['level_code']] ?? 0) > $rank) {
                    $rank = self::RANKS[$incident['level_code']];
                    $detail = (string) $incident['title'];
                }
            }
            $overall = max($overall, $rank);
            $level = self::LEVELS[$rank];
            $components[] = $component + [
                'level' => $level,
                'level_name' => $names[$level] ?? $level,
                'detail' => $detail,
                'uptime' => $history[$code]['uptime'] ?? null,
                'days' => $history[$code]['days'] ?? [],
            ];
        }
        return [
            'overall' => self::LEVELS[$overall],
            'components' => $components,
            'incidents' => $incidents,
            'days' => $days,
            'checked_at' => gmdate('Y-m-d H:i:s', $now),
        ];
    }

    /**
     * Per part: uptime (share of readings not down, or null with none) and the worst level of each local day.
     *
     * @return array{0: array<string, array{uptime: ?float, days: array<string, ?string>}>, 1: list<string>}
     */
    private function history(int $now): array
    {
        $today = substr($this->time->fromUtc(gmdate('Y-m-d H:i:s', $now), 'Y-m-d'), 0, 10);
        $days = [];
        for ($i = self::DAYS - 1; $i >= 0; $i--) {
            $days[] = LocalTime::addDays($today, -$i);
        }
        [$sinceUtc] = $this->time->dayRangeUtc($days[0], $today);
        $out = [];
        $totals = [];
        foreach ($this->status->hourly($sinceUtc) as $row) {
            $day = $this->time->fromUtc($row['hour'], 'Y-m-d');
            $code = $row['component'];
            $out[$code]['days'][$day] = max($out[$code]['days'][$day] ?? 0, $row['worst']);
            $totals[$code]['total'] = ($totals[$code]['total'] ?? 0) + $row['total'];
            $totals[$code]['up'] = ($totals[$code]['up'] ?? 0) + $row['up'];
        }
        $history = [];
        foreach ($this->components() as $code => $_) {
            $byDay = [];
            foreach ($days as $day) {
                $rank = $out[$code]['days'][$day] ?? null;
                $byDay[$day] = $rank === null ? null : self::LEVELS[$rank];
            }
            $total = $totals[$code]['total'] ?? 0;
            $history[$code] = [
                'uptime' => $total > 0 ? round(100 * $totals[$code]['up'] / $total, 2) : null,
                'days' => $byDay,
            ];
        }
        return [$history, $days];
    }

    /** Takes one reading of each part (the status job, every five minutes). Returns how many. */
    public function sample(?int $now = null): int
    {
        $now ??= time();
        $at = gmdate('Y-m-d H:i:s', $now);
        $count = 0;
        foreach ($this->health->components($now) as $code => $part) {
            $this->status->addSample($this->lookups->idFor('status_components', $code), $this->lookups->idFor('status_levels', $part['level']), $at);
            $count++;
        }
        $this->status->pruneSamples(gmdate('Y-m-d H:i:s', $now - self::KEEP_DAYS * 86400));
        return $count;
    }

    // Incidents (platform.status_page.manage)

    /** @return array<string, mixed> */
    public function incident(int $id): array
    {
        return $this->status->incident($id) ?? throw HttpException::notFound();
    }

    public function incidentsPage(int $page): \App\Support\Paginator
    {
        return $this->status->page($page);
    }

    /** @return array<string, list<array{value: int, label: string}>> */
    public function choices(): array
    {
        return [
            'components' => $this->lookups->options('status_components'),
            'levels' => array_values(array_filter($this->lookups->options('status_levels'), fn (array $o): bool => $o['value'] !== $this->lookups->idFor('status_levels', 'ok'))),
            'states' => $this->lookups->options('status_incident_states'),
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function clean(array $input): array
    {
        $choices = $this->choices();
        $v = new Validator($input);
        $values = [
            'title' => $v->text('title', 'a short title', true, 150),
            'body' => $v->text('body', 'what people should know', true, 2000),
            'status_component_id' => $v->choice('status_component_id', 'a part', array_column($choices['components'], 'value'), false),
            'status_level_id' => $v->choice('status_level_id', 'how bad it is', array_column($choices['levels'], 'value')),
            'status_incident_state_id' => $v->choice('status_incident_state_id', 'where it stands', array_column($choices['states'], 'value')),
        ];
        $v->throwIfFailed();
        return $values;
    }

    /** @param array<string, mixed> $input */
    public function createIncident(array $input): int
    {
        $this->auth->require('platform.status_page.manage');
        $values = $this->clean($input);
        $now = gmdate('Y-m-d H:i:s');
        $resolved = $values['status_incident_state_id'] === $this->lookups->idFor('status_incident_states', 'resolved');
        $id = $this->status->createIncident($values + [
            'started_at' => $now,
            'resolved_at' => $resolved ? $now : null,
            'created_by_user_id' => $this->auth->id(),
            'updated_by_user_id' => $this->auth->id(),
        ]);
        $this->audit->record('create', 'status_incident', $id, ['title' => $values['title']]);
        return $id;
    }

    /** @param array<string, mixed> $input */
    public function updateIncident(int $id, array $input): void
    {
        $this->auth->require('platform.status_page.manage');
        $incident = $this->incident($id);
        $values = $this->clean($input);
        $resolved = $values['status_incident_state_id'] === $this->lookups->idFor('status_incident_states', 'resolved');
        $values['resolved_at'] = $resolved ? ($incident['resolved_at'] ?? gmdate('Y-m-d H:i:s')) : null;
        $values['updated_by_user_id'] = $this->auth->id();
        $this->status->updateIncident($id, $values);
        $this->audit->record($resolved && $incident['resolved_at'] === null ? 'resolve' : 'update', 'status_incident', $id, AuditService::diff($incident, $values));
    }

    public function deleteIncident(int $id): void
    {
        $this->auth->require('platform.status_page.manage');
        $this->incident($id);
        $this->status->deleteIncident($id);
        $this->audit->record('delete', 'status_incident', $id);
    }
}

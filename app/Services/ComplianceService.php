<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Config;
use App\Core\HttpException;
use App\Core\TenantContext;
use App\Core\ValidationException;
use App\Repositories\AlertRepository;
use App\Repositories\LookupRepository;
use App\Repositories\SchoolRepository;
use App\Repositories\SettingRepository;
use App\Support\LocalTime;
use App\Support\Validator;
use DateTimeImmutable;

/**
 * Expiry alerts (insurance, inspection, instructor and school licences) and the
 * instructors-per-branch check. Rules: docs/13-compliance-and-reports.md.
 */
final class ComplianceService
{
    private const EXPIRY_TYPES = ['insurance_expiry', 'inspection_expiry', 'instructor_licence_expiry', 'medical_fitness_expiry', 'dci_clearance_expiry', 'school_licence_expiry', 'annual_report'];

    public function __construct(
        private readonly AlertRepository $alerts,
        private readonly LookupRepository $lookups,
        private readonly SettingRepository $settings,
        private readonly SchoolRepository $schools,
        private readonly SmsService $sms,
        private readonly TenantContext $tenant,
        private readonly LocalTime $time,
        private readonly Config $config,
        private readonly Auth $auth,
        private readonly AuditService $audit,
    ) {
    }

    /** Days ahead for the first and the final notice, from ALERT_DAYS_AHEAD ("30,7"). @return array{0: int, 1: int} */
    public function leadDays(): array
    {
        $days = array_values(array_filter(
            array_map('intval', array_map('trim', explode(',', $this->config->string('ALERT_DAYS_AHEAD', '30,7')))),
            static fn (int $d): bool => $d >= 0 && $d <= 365,
        ));
        rsort($days);
        if ($days === []) {
            return [30, 7];
        }
        return [$days[0], $days[count($days) - 1]];
    }

    public function minInstructors(): int
    {
        return max(0, min(50, $this->config->int('MIN_INSTRUCTORS_PER_BRANCH', 2)));
    }

    /**
     * Opens and closes the current school's alerts. With $notify, also queues the SMS notices
     * that are due. Returns what changed.
     *
     * @return array{opened: int, closed: int, queued: int}
     */
    public function sync(bool $notify = false): array
    {
        $today = $this->time->today();
        [$first] = $this->leadDays();
        $until = LocalTime::addDays($today, $first);
        $opened = 0;
        $closed = 0;

        foreach ($this->alerts->expiriesUpTo($until) as $e) {
            $typeId = $this->lookups->idFor('alert_types', $e['type']);
            if (!$this->alerts->existsFor($typeId, $e['subject_type'], $e['subject_id'], $e['due_on'])) {
                $this->alerts->create([
                    'branch_id' => $e['branch_id'],
                    'alert_type_id' => $typeId,
                    'subject_type' => $e['subject_type'],
                    'subject_id' => $e['subject_id'],
                    'subject_label' => mb_substr($e['label'], 0, 150),
                    'due_on' => $e['due_on'],
                ]);
                $opened++;
            }
        }

        $current = [];
        foreach ($this->alerts->expiriesUpTo('9999-12-31') as $e) {
            $current[$e['type'] . ':' . $e['subject_id']] = $e;
        }
        $counts = [];
        foreach ($this->alerts->instructorCounts($today) as $row) {
            $counts[$row['branch_id']] = $row;
        }
        $min = $this->minInstructors();
        $openCountAlerts = [];

        foreach ($this->alerts->open() as $alert) {
            $id = (int) $alert['id'];
            if ($alert['type_code'] === 'instructor_count') {
                $branchId = (int) $alert['subject_id'];
                if (!isset($counts[$branchId]) || $counts[$branchId]['qualified'] >= $min) {
                    $this->alerts->update($id, ['resolved_at' => $this->time->nowUtc()]);
                    $closed++;
                } else {
                    $openCountAlerts[$branchId] = true;
                }
                continue;
            }
            $now = $current[$alert['type_code'] . ':' . $alert['subject_id']] ?? null;
            if ($now === null || $now['due_on'] !== $alert['due_on'] || $now['due_on'] > $until) {
                $this->alerts->update($id, ['resolved_at' => $this->time->nowUtc()]);
                $closed++;
                continue;
            }
            $label = mb_substr($now['label'], 0, 150);
            if ($now['branch_id'] !== ($alert['branch_id'] === null ? null : (int) $alert['branch_id']) || $label !== $alert['subject_label']) {
                $this->alerts->update($id, ['branch_id' => $now['branch_id'], 'subject_label' => $label]);
            }
        }

        $countTypeId = $this->lookups->idFor('alert_types', 'instructor_count');
        foreach ($counts as $branchId => $row) {
            if ($row['qualified'] < $min && !isset($openCountAlerts[$branchId])) {
                $this->alerts->create([
                    'branch_id' => $branchId,
                    'alert_type_id' => $countTypeId,
                    'subject_type' => 'branch',
                    'subject_id' => $branchId,
                    'subject_label' => mb_substr($row['branch_name'], 0, 150),
                    'due_on' => null,
                ]);
                $opened++;
            }
        }

        $queued = $notify ? $this->notify($today) : 0;
        return ['opened' => $opened, 'closed' => $closed, 'queued' => $queued];
    }

    /** Queues the first and final SMS notices that are due. Returns how many SMS were queued. */
    private function notify(string $today): int
    {
        if (($this->settings->all()['alert_sms_enabled'] ?? '1') === '0') {
            return 0;
        }
        [$first, $final] = $this->leadDays();
        $min = $this->minInstructors();
        $queued = 0;
        foreach ($this->alerts->open() as $alert) {
            $stage = null;
            $daysLeft = null;
            if ($alert['due_on'] === null) {
                $stage = $alert['first_notice_sent_at'] === null ? 'first' : null;
            } else {
                $daysLeft = (int) (new DateTimeImmutable($today))->diff(new DateTimeImmutable((string) $alert['due_on']))->format('%r%a');
                if ($daysLeft <= $final && $alert['final_notice_sent_at'] === null) {
                    $stage = 'final';
                } elseif ($daysLeft <= $first && $alert['first_notice_sent_at'] === null) {
                    $stage = 'first';
                }
            }
            if ($stage === null) {
                continue;
            }
            $branchId = $alert['branch_id'] === null ? null : (int) $alert['branch_id'];
            $message = $this->message($alert, $daysLeft, $min);
            foreach ($this->alerts->staffHolding('compliance.alerts_receive', $branchId) as $user) {
                $key = sprintf('alert:%d:%s:%d', (int) $alert['id'], $stage, $user['id']);
                if ($this->sms->queue('alert', $user['phone'], $message, 'alert', (int) $alert['id'], $key, $branchId) !== null) {
                    $queued++;
                }
            }
            $now = $this->time->nowUtc();
            $this->alerts->update((int) $alert['id'], $stage === 'final'
                ? ['final_notice_sent_at' => $now, 'first_notice_sent_at' => $alert['first_notice_sent_at'] ?? $now]
                : ['first_notice_sent_at' => $now]);
        }
        return $queued;
    }

    /** @param array<string, mixed> $alert */
    private function message(array $alert, ?int $daysLeft, int $min): string
    {
        $school = $this->sms->schoolName();
        $label = (string) $alert['subject_label'];
        if ($alert['type_code'] === 'instructor_count') {
            return sprintf('%s: %s branch has fewer than %d qualified instructors. Add or renew an instructor to keep it compliant.', $school, $label, $min);
        }
        $what = match ($alert['type_code']) {
            'insurance_expiry' => "The insurance of {$label}",
            'inspection_expiry' => "The inspection of {$label}",
            'instructor_licence_expiry' => "{$label}'s instructor licence",
            'medical_fitness_expiry' => "{$label}'s medical fitness certificate",
            'dci_clearance_expiry' => "{$label}'s DCI clearance",
            'annual_report' => 'The annual report to NTSA',
            default => 'Your school NTSA licence',
        };
        $date = (new DateTimeImmutable((string) $alert['due_on']))->format('j M Y');
        if ($daysLeft !== null && $daysLeft < 0) {
            return "{$school}: {$what} expired on {$date}. Renew it as soon as you can.";
        }
        $when = $daysLeft === 0 ? 'today' : ($daysLeft === 1 ? 'tomorrow' : "in {$daysLeft} days");
        return "{$school}: {$what} expires on {$date} ({$when}). Please renew it in time.";
    }

    /** Finds an alert the user may see. @return array<string, mixed> */
    public function find(int $id): array
    {
        $alert = $this->alerts->find($id);
        if ($alert === null || !$this->visible($alert, 'compliance.alerts_view')) {
            throw HttpException::notFound();
        }
        return $alert;
    }

    /** @param array<string, mixed> $alert */
    private function visible(array $alert, string $permission): bool
    {
        return $alert['branch_id'] === null
            ? $this->auth->coversAllBranches($permission)
            : $this->auth->canInBranch($permission, (int) $alert['branch_id']);
    }

    /** Closes an expiry alert by hand with a note. @param array<string, mixed> $input */
    public function resolve(int $id, array $input): void
    {
        $alert = $this->find($id);
        if (!$this->visible($alert, 'compliance.alerts_resolve')) {
            throw HttpException::forbidden();
        }
        if ($alert['resolved_at'] !== null) {
            throw new ValidationException(['_form' => 'This alert is already closed.']);
        }
        if (!in_array($alert['type_code'], self::EXPIRY_TYPES, true)) {
            throw new ValidationException(['_form' => 'This alert closes by itself once the branch has enough qualified instructors.']);
        }
        $v = new Validator($input);
        $note = $v->text('resolution_note', 'a note on what was done', true, 255);
        $v->throwIfFailed();
        $this->alerts->update($id, ['resolved_at' => $this->time->nowUtc(), 'resolved_by_user_id' => $this->auth->id(), 'resolution_note' => $note]);
        $this->audit->record('resolve', 'alert', $id, ['note' => $note]);
    }

    /** Updates the school's NTSA licence (compliance.school_licence_update) and rechecks alerts. @param array<string, mixed> $input */
    public function updateSchoolLicence(array $input): void
    {
        $this->auth->require('compliance.school_licence_update');
        $v = new Validator($input);
        $values = [
            'ntsa_licence_no' => $v->text('ntsa_licence_no', 'the NTSA licence number', false, 50),
            'licence_expires_on' => $v->date('licence_expires_on', 'the licence expiry', false, '2000-01-01', '2100-12-31'),
        ];
        $v->throwIfFailed();
        $before = $this->tenant->school();
        $this->schools->updateOwn($this->tenant->schoolId(), $values);
        $this->tenant->set(array_merge($before, $values));
        $this->audit->record('update', 'school', $this->tenant->schoolId(), AuditService::diff($before, $values));
        $this->sync();
    }

    /** Updates the school's NTSA registration detail (compliance.school_registration_update). @param array<string, mixed> $input */
    public function updateSchoolRegistration(array $input): void
    {
        $this->auth->require('compliance.school_registration_update');
        $v = new Validator($input);
        $values = [
            'kra_pin' => $v->text('kra_pin', 'the KRA PIN', false, 20),
            'registration_cert_no' => $v->text('registration_cert_no', 'the registration certificate number', false, 50),
            'directors_info' => $v->text('directors_info', "the directors' details", false, 2000),
            'licence_displayed' => in_array((string) ($input['licence_displayed'] ?? ''), ['1', 'on'], true) ? 1 : 0,
        ];
        if ($values['kra_pin'] !== null) {
            $values['kra_pin'] = strtoupper($values['kra_pin']);
        }
        $v->throwIfFailed();
        $before = $this->tenant->school();
        $this->schools->updateOwn($this->tenant->schoolId(), $values);
        $this->tenant->set(array_merge($before, $values));
        $this->audit->record('update', 'school', $this->tenant->schoolId(), AuditService::diff($before, $values));
    }

    /**
     * Qualified instructors per branch the user can see, for the Compliance page.
     *
     * @param list<int>|null $branchIds
     * @return list<array{branch_id: int, branch_name: string, qualified: int, short: bool}>
     */
    public function instructorCounts(?array $branchIds): array
    {
        $min = $this->minInstructors();
        $rows = [];
        foreach ($this->alerts->instructorCounts($this->time->today()) as $row) {
            if ($branchIds !== null && !in_array($row['branch_id'], $branchIds, true)) {
                continue;
            }
            $rows[] = $row + ['short' => $row['qualified'] < $min];
        }
        return $rows;
    }
}

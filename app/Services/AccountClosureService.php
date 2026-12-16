<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Repositories\ErasureRepository;
use App\Repositories\LookupRepository;
use App\Repositories\SchoolRepository;
use App\Support\Validator;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Closing a school's account, reopening it, and erasing a closed school's data once the
 * retention period (RETENTION_DAYS_AFTER_CLOSURE) has passed. See docs/15-privacy-and-consent.md.
 */
final class AccountClosureService
{
    public function __construct(
        private readonly Database $db,
        private readonly SchoolRepository $schools,
        private readonly LookupRepository $lookups,
        private readonly ErasureRepository $erasure,
        private readonly AuditService $audit,
        private readonly Auth $auth,
        private readonly Config $config,
    ) {
    }

    /**
     * The owner closes the school's account. It closes at once; nobody can log in after this.
     * They type the school's name to confirm and say why.
     *
     * @param array<string, mixed> $input confirm_name, close_reason
     */
    public function close(int $schoolId, array $input): void
    {
        $this->auth->require('subscription.close');
        $school = $this->schools->findByIdAcrossSchoolsForPlatform($schoolId) ?? throw HttpException::notFound();
        $v = new Validator($input);
        if (mb_strtolower(trim($v->raw('confirm_name'))) !== mb_strtolower(trim((string) $school['name']))) {
            $v->error('confirm_name', "Type the school's name exactly as shown to confirm.");
        }
        $reason = $v->text('close_reason', 'a reason', true, 255);
        $v->throwIfFailed();
        if ($school['status_code'] === 'cancelled') {
            throw ValidationException::single('_form', 'This account is already closed.');
        }
        $this->db->transaction(function () use ($schoolId, $school, $reason): void {
            $this->schools->updateAcrossSchoolsForPlatform($schoolId, [
                'school_status_id' => $this->lookups->idFor('school_statuses', 'cancelled'),
                'closed_at' => $this->db->now(),
                'closed_by_user_id' => $this->auth->id(),
                'close_reason' => $reason,
            ]);
            $this->audit->record('close_account', 'school', $schoolId, ['status' => $school['status_code'], 'reason' => $reason], $schoolId);
        });
    }

    /**
     * Platform staff reopen a school its owner closed, while its data is still there. It comes back
     * suspended, so staff reopen it fully on purpose, as with a deleted school.
     */
    public function reopen(int $schoolId, string $why): void
    {
        $this->auth->require('platform.schools.reopen_closed');
        $school = $this->schools->findByIdAcrossSchoolsForPlatform($schoolId) ?? throw HttpException::notFound();
        $why = trim($why);
        if ($why === '') {
            throw ValidationException::single('why', 'Say why the account is reopened.');
        }
        if ($school['status_code'] !== 'cancelled' || $school['closed_at'] === null) {
            throw ValidationException::single('_form', 'Only an account its owner closed can be reopened here.');
        }
        if ($school['data_erased_at'] !== null) {
            throw ValidationException::single('_form', "This school's data was erased, so it can't be reopened.");
        }
        $this->schools->updateAcrossSchoolsForPlatform($schoolId, [
            'school_status_id' => $this->lookups->idFor('school_statuses', 'suspended'),
            'closed_at' => null,
            'closed_by_user_id' => null,
            'close_reason' => null,
            'suspended_at' => $this->db->now(),
            'suspension_reason' => 'Reopened after the owner closed it. Reactivate it when ready.',
            'suspended_by_billing' => 0,
        ]);
        $details = ['why' => mb_substr($why, 0, 255)];
        $this->audit->record('reopen', 'school', $schoolId, $details, $schoolId);
        $this->audit->record('reopen', 'school', $schoolId, $details, null);
    }

    /** Days a closed school's data is kept, or null when RETENTION_DAYS_AFTER_CLOSURE is not set (kept until staff act). */
    public function retentionDays(): ?int
    {
        $days = trim($this->config->string('RETENTION_DAYS_AFTER_CLOSURE'));
        return ctype_digit($days) && (int) $days > 0 ? (int) $days : null;
    }

    /**
     * Erases the personal details of every closed school past the retention period. Invoices and
     * payments stay. Returns the number of schools erased.
     */
    public function eraseDue(?string $nowUtc = null): int
    {
        $days = $this->retentionDays();
        if ($days === null) {
            return 0;
        }
        $now = new DateTimeImmutable($nowUtc ?? $this->db->now(), new DateTimeZone('UTC'));
        $before = $now->modify("-{$days} days")->format('Y-m-d H:i:s');
        $count = 0;
        foreach ($this->schools->closedBeforeAcrossSchoolsForJobs($before) as $schoolId) {
            $this->eraseSchool($schoolId, $now->format('Y-m-d H:i:s'));
            $count++;
        }
        return $count;
    }

    private function eraseSchool(int $schoolId, string $now): void
    {
        $this->db->transaction(function () use ($schoolId, $now): void {
            $learners = $this->erasure->learnerIdsForSchool($schoolId);
            foreach ($learners as $learnerId) {
                $this->erasure->eraseLearnerForSchool($schoolId, $learnerId, null, 'Retention period after closure ended', $now);
            }
            $this->erasure->eraseStaffAndSettingsForSchool($schoolId, $now);
            $details = ['learners' => count($learners)];
            $this->audit->record('retention_erase', 'school', $schoolId, $details, $schoolId, null);
            $this->audit->record('retention_erase', 'school', $schoolId, $details, null, null);
        });
    }
}

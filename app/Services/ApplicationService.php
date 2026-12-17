<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\TenantContext;
use App\Core\ValidationException;
use App\Repositories\ApplicationRepository;
use App\Repositories\CounterRepository;
use App\Repositories\EnquiryRepository;
use App\Repositories\EnrolmentRepository;
use App\Repositories\LearnerRepository;
use App\Repositories\LookupRepository;
use App\Repositories\PaymentPlanRepository;
use App\Repositories\SettingRepository;
use App\Support\Money;
use App\Support\Paginator;
use App\Support\Validator;

/**
 * The staff side of the public page: the application list, Admit (which makes
 * the learner, enrolment, plan and first payment in one transaction), Reject,
 * and enquiry status changes. See docs/16-public-school-page.md.
 */
final class ApplicationService
{
    public function __construct(
        private readonly Database $db,
        private readonly ApplicationRepository $applications,
        private readonly EnquiryRepository $enquiries,
        private readonly LearnerRepository $learners,
        private readonly EnrolmentRepository $enrolments,
        private readonly PaymentPlanRepository $plans,
        private readonly CounterRepository $counters,
        private readonly SettingRepository $settings,
        private readonly LookupRepository $lookups,
        private readonly PaymentService $payments,
        private readonly SmsService $sms,
        private readonly Auth $auth,
        private readonly AuditService $audit,
        private readonly TenantContext $tenant,
    ) {
    }

    /** @param list<int>|null $scope */
    private function scope(string $permission): ?array
    {
        return $this->auth->coversAllBranches($permission) ? null : $this->auth->branchScope($permission);
    }

    /** @param array<string, mixed> $query */
    public function list(array $query, int $page): Paginator
    {
        $this->auth->require('applications.view');
        $status = (string) ($query['status'] ?? '');
        $status = in_array($status, ['awaiting_deposit', 'paid', 'admitted', 'rejected', 'expired'], true) ? $status : null;
        return $this->applications->list($this->scope('applications.view'), $status, trim((string) ($query['search'] ?? '')), $page);
    }

    /** @return array<string, mixed> */
    public function find(int $id): array
    {
        $application = $this->applications->find($id) ?? throw HttpException::notFound();
        $this->auth->requireInBranch('applications.view', (int) $application['branch_id']);
        $application['possible_learners'] = $this->applications->possibleLearners($id);
        return $application;
    }

    /** @return list<array{value: int, label: string}> */
    public function statusOptions(): array
    {
        return $this->lookups->options('online_application_statuses');
    }

    /**
     * Turns a paid application into a learner, enrolment, payment plan and the
     * deposit's first payment, in one transaction (docs/16 step 5).
     *
     * @return int the new enrolment id
     */
    public function admit(int $id): int
    {
        $application = $this->find($id);
        $this->auth->requireInBranch('applications.admit', (int) $application['branch_id']);
        if (!self::admittable($application)) {
            throw ValidationException::single('_form', 'Only a paid application (or one asking no deposit) can be admitted.');
        }
        return $this->db->transaction(function () use ($application): int {
            $locked = $this->applications->lockForUpdate((int) $application['id']);
            if ($locked === null || !self::admittable($locked + ['status_code' => $this->lookups->codeFor('online_application_statuses', (int) $locked['online_application_status_id'])])) {
                throw ValidationException::single('_form', 'This application is no longer waiting for a decision.');
            }
            $prefix = (string) ($this->settings->all()['learner_no_prefix'] ?? 'L');
            $learnerNo = $prefix . str_pad((string) $this->counters->next('learner_no'), 5, '0', STR_PAD_LEFT);
            $minor = LearnerService::isMinor($application['date_of_birth'], gmdate('Y-m-d'));
            $learnerId = $this->learners->create([
                'branch_id' => (int) $application['branch_id'],
                'learner_no' => $learnerNo,
                'first_name' => $application['first_name'],
                'middle_name' => $application['middle_name'],
                'last_name' => $application['last_name'],
                'phone' => $application['phone'],
                'id_document_type_id' => $application['id_document_type_id'],
                'id_number' => $application['id_number'],
                'date_of_birth' => $application['date_of_birth'],
                'guardian_first_name' => $minor ? $application['guardian_first_name'] : null,
                'guardian_middle_name' => $minor ? $application['guardian_middle_name'] : null,
                'guardian_last_name' => $minor ? $application['guardian_last_name'] : null,
                'guardian_phone' => $minor ? $application['guardian_phone'] : null,
                'guardian_relationship_id' => $minor ? $application['guardian_relationship_id'] : null,
                'guardian_consent_at' => $minor ? $this->db->now() : null,
                'guardian_consent_by_user_id' => $minor ? $this->auth->id() : null,
                'notes' => 'Applied online as ' . $application['application_number'] . '.',
                'created_by_user_id' => $this->auth->id(),
            ]);
            $price = (float) ($application['course_price'] ?? $this->coursePrice((int) $application['course_id']));
            $enrolmentId = $this->enrolments->create([
                'branch_id' => (int) $application['branch_id'],
                'learner_id' => $learnerId,
                'course_id' => (int) $application['course_id'],
                'enrolment_status_id' => $this->lookups->idFor('enrolment_statuses', 'active'),
                'starts_on' => gmdate('Y-m-d'),
                'price' => Money::toDecimal((int) round($price * 100)),
                'discount' => '0.00',
                'balance' => Money::toDecimal((int) round($price * 100)),
                'created_by_user_id' => $this->auth->id(),
            ]);
            $paid = (float) ($application['paid_amount'] ?? 0);
            $this->plans->save($enrolmentId, [
                'payment_plan_type_id' => $this->lookups->idFor('payment_plan_types', 'pay_as_you_go'),
                'deposit' => Money::toDecimal((int) round($paid * 100)),
                'instalment_amount' => '0.00',
                'instalment_count' => 0,
                'due_day' => null,
            ]);
            if ($paid > 0 && $application['paid_mpesa_receipt'] !== null) {
                $this->payments->recordMpesa(
                    $enrolmentId,
                    Money::toDecimal((int) round($paid * 100)),
                    'mpesa_stk',
                    'stk',
                    (string) $application['paid_mpesa_receipt'],
                    (string) ($application['paid_at'] ?? gmdate('Y-m-d H:i:s')),
                    $this->auth->id(),
                    'Deposit paid online as ' . $application['application_number'],
                );
            } elseif ($paid > 0) {
                $this->payments->recordOffice(
                    $enrolmentId,
                    Money::toDecimal((int) round($paid * 100)),
                    (string) ($application['paid_at'] ?? gmdate('Y-m-d H:i:s')),
                    $this->auth->id(),
                    'Deposit paid at the office as ' . $application['application_number'],
                );
            }
            $this->applications->update((int) $application['id'], [
                'online_application_status_id' => $this->lookups->idFor('online_application_statuses', 'admitted'),
                'learner_id' => $learnerId,
                'enrolment_id' => $enrolmentId,
                'decided_by_user_id' => $this->auth->id(),
                'decided_at' => $this->db->now(),
            ]);
            $this->audit->record('create', 'learner', $learnerId, ['learner_no' => $learnerNo, 'from_application' => (int) $application['id']]);
            $this->audit->record('create', 'enrolment', $enrolmentId, ['learner_id' => $learnerId, 'from_application' => (int) $application['id']]);
            $this->sms->queue('other', (string) $application['phone'], sprintf(
                '%s: Hi %s, you are in! Your learner number is %s. Use it to pay your fees by M-Pesa.',
                $this->sms->schoolName(),
                (string) $application['first_name'],
                $learnerNo,
            ), 'online_application', (int) $application['id'], null, (int) $application['branch_id']);
            return $enrolmentId;
        });
    }

    /** Admitted when the deposit is confirmed, or when the course asks none. @param array<string, mixed> $application */
    private static function admittable(array $application): bool
    {
        if ($application['status_code'] === 'paid') {
            return true;
        }
        return $application['status_code'] === 'awaiting_deposit' && (float) ($application['deposit_amount'] ?? 0) <= 0;
    }

    /**
     * Records a deposit paid at the office (cash, bank, a till the app does not
     * see): awaiting_deposit -> paid, then the normal admit path applies.
     */
    public function markPaid(int $id): void
    {
        $application = $this->find($id);
        $this->auth->requireInBranch('applications.admit', (int) $application['branch_id']);
        if ($application['status_code'] !== 'awaiting_deposit') {
            throw ValidationException::single('_form', 'Only an application waiting for a deposit can be marked paid.');
        }
        if ((float) ($application['deposit_amount'] ?? 0) <= 0) {
            throw ValidationException::single('_form', 'This application has no deposit to record.');
        }
        $this->applications->update($id, [
            'online_application_status_id' => $this->lookups->idFor('online_application_statuses', 'paid'),
            'paid_at' => gmdate('Y-m-d H:i:s'),
            'paid_amount' => $application['deposit_amount'],
        ]);
        $this->audit->record('update', 'online_application', $id, ['status' => 'paid', 'channel' => 'office']);
    }

    /** Rejects the application with a reason; a paid deposit is flagged for refund. @param array<string, mixed> $input */
    public function reject(int $id, array $input): void
    {
        $application = $this->find($id);
        $this->auth->requireInBranch('applications.reject', (int) $application['branch_id']);
        if (!in_array($application['status_code'], ['awaiting_deposit', 'paid'], true)) {
            throw ValidationException::single('_form', 'This application already has a decision.');
        }
        $v = new Validator($input);
        $reason = $v->text('reject_reason', 'a reason', true, 255);
        $v->throwIfFailed();
        $this->applications->update($id, [
            'online_application_status_id' => $this->lookups->idFor('online_application_statuses', 'rejected'),
            'reject_reason' => $reason,
            'decided_by_user_id' => $this->auth->id(),
            'decided_at' => $this->db->now(),
        ]);
        $this->audit->record('update', 'online_application', $id, ['status' => 'rejected', 'reason' => $reason]);
    }

    private function coursePrice(int $courseId): float
    {
        return (float) $this->db->value('SELECT price FROM courses WHERE id = ? AND school_id = ?', [$courseId, $this->tenant->schoolId()]);
    }

    // ---------------------------------------------------------------- enquiries

    /** @param array<string, mixed> $query */
    public function enquiryList(array $query, int $page): Paginator
    {
        $this->auth->require('enquiries.view');
        $status = (string) ($query['status'] ?? '');
        $status = in_array($status, ['new', 'called', 'enrolled', 'closed'], true) ? $status : null;
        return $this->enquiries->list($this->scope('enquiries.view'), $status, trim((string) ($query['search'] ?? '')), $page);
    }

    /** @return array<string, mixed> */
    public function findEnquiry(int $id): array
    {
        $enquiry = $this->enquiries->find($id) ?? throw HttpException::notFound();
        $this->auth->requireInBranch('enquiries.view', (int) $enquiry['branch_id']);
        return $enquiry;
    }

    /** @param array<string, mixed> $input */
    public function updateEnquiry(int $id, array $input): void
    {
        $enquiry = $this->findEnquiry($id);
        $this->auth->requireInBranch('enquiries.update', (int) $enquiry['branch_id']);
        $v = new Validator($input);
        $statusIds = array_column($this->lookups->options('online_enquiry_statuses'), 'value');
        $statusId = $v->choice('online_enquiry_status_id', 'a status', $statusIds);
        $v->throwIfFailed();
        $this->enquiries->update($id, [
            'online_enquiry_status_id' => $statusId,
            'handled_by_user_id' => $this->auth->id(),
            'handled_at' => $this->db->now(),
        ]);
        $this->audit->record('update', 'online_enquiry', $id, ['status_id' => $statusId]);
    }

    /** @return list<array{value: int, label: string}> */
    public function enquiryStatusOptions(): array
    {
        return $this->lookups->options('online_enquiry_statuses');
    }
}

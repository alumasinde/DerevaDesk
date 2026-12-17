<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Repositories\CourseRepository;
use App\Repositories\EnrolmentRepository;
use App\Repositories\LessonRepository;
use App\Repositories\LookupRepository;
use App\Repositories\PaymentPlanRepository;
use App\Support\LocalTime;
use App\Support\Money;
use App\Support\Validator;

/** Enrolments of learners on courses, their payment plans and status. */
final class EnrolmentService
{
    /** Days NTSA makes a learner wait before rebooking a failed test. */
    private const RETEST_COOLDOWN_DAYS = 14;

    /** Mock score NTSA wants a learner at before the real test. */
    private const MOCK_PASS_MARK = 70;

    /** @var list<string> */
    private array $updateWarnings = [];

    public function __construct(
        private readonly Database $db,
        private readonly EnrolmentRepository $enrolments,
        private readonly PaymentPlanRepository $plans,
        private readonly CourseRepository $courses,
        private readonly LessonRepository $lessons,
        private readonly LookupRepository $lookups,
        private readonly LearnerService $learners,
        private readonly Auth $auth,
        private readonly AuditService $audit,
        private readonly LocalTime $time,
    ) {
    }

    /** @return array<string, mixed> */
    public function find(int $id, string $permission = 'enrolments.view'): array
    {
        $enrolment = $this->enrolments->find($id);
        if ($enrolment === null || !$this->auth->canInBranch('learners.view', (int) $enrolment['branch_id'])) {
            throw HttpException::notFound();
        }
        $this->auth->requireInBranch($permission, (int) $enrolment['branch_id']);
        return $enrolment;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed> plan values
     */
    private function cleanPlan(Validator $v, int $totalCents): array
    {
        $types = $this->lookups->options('payment_plan_types');
        $typeId = $v->choice('payment_plan_type_id', 'a payment plan', array_column($types, 'value'));
        $code = $this->lookups->codeFor('payment_plan_types', $typeId);
        $plan = ['payment_plan_type_id' => $typeId, 'deposit' => '0.00', 'instalment_amount' => '0.00', 'instalment_count' => 0, 'due_day' => null];
        if ($code === 'instalments') {
            $deposit = $v->money('deposit', 'a deposit', false) ?? 0;
            $count = $v->integer('instalment_count', 'the number of instalments', 1, 24) ?? 1;
            $dueDay = $v->integer('due_day', 'the due day', 1, 28, false);
            if ($deposit > $totalCents) {
                $v->error('deposit', 'The deposit is more than the course fee.');
            }
            $instalment = (int) ceil(max(0, $totalCents - $deposit) / max(1, $count));
            $plan = ['payment_plan_type_id' => $typeId, 'deposit' => Money::toDecimal($deposit), 'instalment_amount' => Money::toDecimal($instalment), 'instalment_count' => $count, 'due_day' => $dueDay];
        }
        return $plan;
    }

    /** @param array<string, mixed> $input */
    public function create(int $learnerId, array $input): int
    {
        $learner = $this->learners->find($learnerId, 'enrolments.create');
        $v = new Validator($input);
        $courseOptions = $this->courses->options();
        $courseId = $v->choice('course_id', 'a course', array_column($courseOptions, 'value'));
        $startsOn = $v->date('starts_on', 'the start date');
        $discountCents = 0;
        if ($v->raw('discount') !== '') {
            if (!$this->auth->canInBranch('enrolments.apply_discount', (int) $learner['branch_id'])) {
                $v->error('discount', "You can't give discounts.");
            } else {
                $discountCents = $v->money('discount', 'a discount', false) ?? 0;
            }
        }
        $course = $courseId === null ? null : $this->courses->find($courseId);
        $priceCents = $course === null ? 0 : (int) Money::toCents($course['price']);
        if ($discountCents > $priceCents) {
            $v->error('discount', 'The discount is more than the course fee.');
        }
        $plan = $this->cleanPlan($v, $priceCents - $discountCents);
        $v->throwIfFailed();

        return $this->db->transaction(function () use ($learner, $courseId, $startsOn, $priceCents, $discountCents, $plan): int {
            $id = $this->enrolments->create([
                'branch_id' => (int) $learner['branch_id'],
                'learner_id' => (int) $learner['id'],
                'course_id' => $courseId,
                'enrolment_status_id' => $this->lookups->idFor('enrolment_statuses', 'active'),
                'starts_on' => $startsOn,
                'price' => Money::toDecimal($priceCents),
                'discount' => Money::toDecimal($discountCents),
                'balance' => Money::toDecimal($priceCents - $discountCents),
                'created_by_user_id' => $this->auth->id(),
            ]);
            $this->plans->save($id, $plan);
            $this->audit->record('create', 'enrolment', $id, ['learner_id' => (int) $learner['id'], 'course_id' => $courseId, 'price' => Money::toDecimal($priceCents), 'discount' => Money::toDecimal($discountCents)]);
            return $id;
        });
    }

    /** Warnings collected by the last update() call, shown after the redirect. @return list<string> */
    public function updateWarnings(): array
    {
        return $this->updateWarnings;
    }

    /** @param array<string, mixed> $input */
    public function update(int $id, array $input): void
    {
        $this->updateWarnings = [];
        $enrolment = $this->find($id, 'enrolments.update');
        $branchId = (int) $enrolment['branch_id'];
        $v = new Validator($input);
        $values = ['starts_on' => $v->date('starts_on', 'the start date')];

        $statusIds = array_column($this->lookups->options('enrolment_statuses'), 'value');
        $statusId = $v->choice('enrolment_status_id', 'a status', $statusIds);
        if ($statusId !== null && $statusId !== (int) $enrolment['enrolment_status_id']) {
            if (!$this->auth->canInBranch('enrolments.change_status', $branchId)) {
                $v->error('enrolment_status_id', "You can't change the status.");
            }
            $values['enrolment_status_id'] = $statusId;
        }

        $testDate = $v->date('test_date', 'the test date', false);
        $resultIds = array_column($this->lookups->options('test_results'), 'value');
        $resultId = $v->choice('test_result_id', 'a test result', $resultIds, false);
        if ($testDate !== $enrolment['test_date'] || $resultId !== ($enrolment['test_result_id'] === null ? null : (int) $enrolment['test_result_id'])) {
            if (!$this->auth->canInBranch('enrolments.record_test_result', $branchId)) {
                $v->error('test_result_id', "You can't record test results.");
            }
            $values['test_date'] = $testDate;
            $values['test_result_id'] = $resultId;
            // After a failed NTSA test, rebooking waits out the cooldown.
            if ($testDate !== null && $testDate !== $enrolment['test_date']
                && ($enrolment['test_result_code'] ?? null) === 'failed' && $enrolment['test_date'] !== null) {
                $earliest = date('Y-m-d', strtotime($enrolment['test_date'] . ' +' . self::RETEST_COOLDOWN_DAYS . ' days'));
                if ($testDate < $earliest) {
                    $v->error('test_date', 'A retest waits ' . self::RETEST_COOLDOWN_DAYS . ' days after a failed test. The earliest new date is ' . date('j M Y', strtotime($earliest)) . '.');
                }
            }
            // NTSA order: sit a mock test and reach the pass mark first. Warn, never block.
            if ($testDate !== null && $testDate !== $enrolment['test_date']) {
                $best = $this->lessons->bestMockScore(
                    $id,
                    $this->lookups->idFor('lesson_types', 'mock_test'),
                    $this->lookups->idFor('lesson_statuses', 'done'),
                );
                if ($best === null) {
                    $this->updateWarnings[] = 'No mock test is done yet. Book one and mark it before the NTSA test.';
                } elseif ($best < self::MOCK_PASS_MARK) {
                    $this->updateWarnings[] = 'Their best mock score is ' . $best . '/100. NTSA wants ' . self::MOCK_PASS_MARK . ' or more before the test.';
                }
            }
        }

        $priceCents = (int) Money::toCents($enrolment['price']);
        $oldDiscount = (int) Money::toCents($enrolment['discount']);
        $discountCents = $v->raw('discount') === '' ? 0 : ($v->money('discount', 'a discount', false) ?? $oldDiscount);
        if ($discountCents !== $oldDiscount) {
            if (!$this->auth->canInBranch('enrolments.apply_discount', $branchId)) {
                $v->error('discount', "You can't give discounts.");
            } elseif ($discountCents > $priceCents) {
                $v->error('discount', 'The discount is more than the course fee.');
            }
        }
        $plan = $this->cleanPlan($v, $priceCents - $discountCents);
        $v->throwIfFailed();

        $this->db->transaction(function () use ($id, $enrolment, $values, $discountCents, $oldDiscount, $plan): void {
            $this->enrolments->lockForUpdate($id);
            if ($discountCents !== $oldDiscount) {
                $values['discount'] = Money::toDecimal($discountCents);
            }
            $this->enrolments->update($id, $values);
            if ($discountCents !== $oldDiscount) {
                $balance = $this->enrolments->computedBalance($id);
                if ((int) Money::toCents($balance) < 0) {
                    throw ValidationException::single('discount', 'With this discount they would have paid more than the fee. Reverse a payment first.');
                }
                $this->enrolments->update($id, ['balance' => $balance]);
            }
            $this->plans->save($id, $plan);
            $this->audit->record('update', 'enrolment', $id, AuditService::diff($enrolment, $values));
        });
    }

    public function delete(int $id): void
    {
        $enrolment = $this->find($id, 'enrolments.delete');
        if ((float) $enrolment['price'] - (float) $enrolment['discount'] - (float) $enrolment['balance'] > 0.004) {
            throw new ValidationException(['_form' => 'This enrolment has payments. Reverse them first, or mark it withdrawn.']);
        }
        $this->enrolments->softDelete($id);
        $this->audit->record('delete', 'enrolment', $id);
    }
}

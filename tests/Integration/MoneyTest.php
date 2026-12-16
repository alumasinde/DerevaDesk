<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Container;
use App\Core\ValidationException;
use App\Repositories\LookupRepository;
use App\Services\CourseService;
use App\Services\EnrolmentService;
use App\Services\LearnerService;
use App\Services\PaymentService;

/** Enrolments, payment plans, payments, receipts and reversals keep balances right. */
final class MoneyTest extends IntegrationTestCase
{
    private Container $c;
    private int $enrolmentId;

    protected function setUp(): void
    {
        parent::setUp();
        $school = $this->createSchool();
        $this->c = $this->actingAs($school['owner_id']);
        $lookups = $this->c->get(LookupRepository::class);
        $course = $this->c->get(CourseService::class)->create([
            'licence_class_id' => (string) $lookups->idFor('licence_classes', 'B2'), 'name' => 'Manual car', 'lessons' => '30', 'price' => '18,000',
        ]);
        $learner = $this->c->get(LearnerService::class)->create([
            'branch_id' => (string) $school['branch_id'], 'first_name' => 'Sample', 'last_name' => 'Learner', 'phone' => '0733123456',
        ]);
        $this->enrolmentId = $this->c->get(EnrolmentService::class)->create($learner['id'], [
            'course_id' => (string) $course, 'starts_on' => '2026-12-01', 'discount' => '1000',
            'payment_plan_type_id' => (string) $lookups->idFor('payment_plan_types', 'instalments'),
            'deposit' => '5000', 'instalment_count' => '3', 'due_day' => '5',
        ]);
    }

    private function balance(): string
    {
        return (string) $this->db->value('SELECT balance FROM enrolments WHERE id = ?', [$this->enrolmentId]);
    }

    private function pay(string $amount, string $method = 'cash', string $reference = ''): int
    {
        return $this->c->get(PaymentService::class)->record($this->enrolmentId, [
            'amount' => $amount,
            'payment_method_id' => (string) $this->c->get(LookupRepository::class)->idFor('payment_methods', $method),
            'reference' => $reference,
        ]);
    }

    public function testEnrolmentStartsWithTheDiscountedFeeAndAPlan(): void
    {
        self::assertSame('17000.00', $this->balance());
        $plan = $this->db->one('SELECT * FROM payment_plans WHERE enrolment_id = ?', [$this->enrolmentId]);
        self::assertNotNull($plan);
        self::assertSame('5000.00', $plan['deposit']);
        self::assertSame('4000.00', $plan['instalment_amount']);
        self::assertSame(3, (int) $plan['instalment_count']);
    }

    public function testPaymentsReduceTheBalanceAndGetReceiptNumbers(): void
    {
        $first = $this->pay('5000');
        $second = $this->pay('2500.50', 'mpesa_till', 'slk4h7xq2b');
        self::assertSame('9499.50', $this->balance());
        $receipts = array_column($this->db->all('SELECT receipt_no FROM payments WHERE id IN (?, ?) ORDER BY id', [$first, $second]), 'receipt_no');
        self::assertSame(['RCT-000001', 'RCT-000002'], $receipts);
        self::assertSame('SLK4H7XQ2B', $this->db->value('SELECT mpesa_receipt FROM payments WHERE id = ?', [$second]));
    }

    public function testOverpaymentsAndBadMpesaCodesAreRefused(): void
    {
        foreach ([['17000.01', 'cash', ''], ['100', 'mpesa_paybill', 'TOO-SHORT'], ['0', 'cash', '']] as [$amount, $method, $reference]) {
            try {
                $this->pay($amount, $method, $reference);
                self::fail("Payment of {$amount} by {$method} should be refused.");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->pay('100', 'mpesa_paybill', 'ABCDE12345');
        $this->expectException(ValidationException::class);
        $this->pay('100', 'mpesa_paybill', 'abcde12345');
    }

    public function testReversalRestoresTheBalanceOnce(): void
    {
        $id = $this->pay('7000');
        $payments = $this->c->get(PaymentService::class);
        $payments->reverse($id, 'Recorded on the wrong learner');
        self::assertSame('17000.00', $this->balance());

        try {
            $payments->reverse($id, 'Again');
            self::fail('A payment can only be reversed once.');
        } catch (ValidationException) {
            self::assertSame('17000.00', $this->balance());
        }
        self::assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM audit_log a JOIN audit_actions aa ON aa.id = a.audit_action_id WHERE a.subject_type = 'payment' AND a.subject_id = ? AND aa.code = 'reverse'", [$id]));
    }

    public function testDiscountCannotPushPaidPastTheFee(): void
    {
        $this->pay('16000');
        $enrolment = $this->c->get(EnrolmentService::class)->find($this->enrolmentId);
        $input = [
            'starts_on' => '2026-12-01', 'enrolment_status_id' => (string) $enrolment['enrolment_status_id'],
            'payment_plan_type_id' => (string) $this->c->get(LookupRepository::class)->idFor('payment_plan_types', 'full'),
        ];
        $this->c->get(EnrolmentService::class)->update($this->enrolmentId, $input + ['discount' => '1500']);
        self::assertSame('500.00', $this->balance());

        $this->expectException(ValidationException::class);
        $this->c->get(EnrolmentService::class)->update($this->enrolmentId, $input + ['discount' => '2500']);
    }

    public function testEnrolmentsWithPaymentsCannotBeDeleted(): void
    {
        $this->pay('100');
        $this->expectException(ValidationException::class);
        $this->c->get(EnrolmentService::class)->delete($this->enrolmentId);
    }
}

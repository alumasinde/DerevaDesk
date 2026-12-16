<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Container;
use App\Core\ValidationException;
use App\Jobs\SmsQueueJob;
use App\Repositories\LookupRepository;
use App\Services\CourseService;
use App\Services\EnrolmentService;
use App\Services\LearnerService;
use App\Services\PaymentService;
use App\Services\ReminderService;
use App\Services\SettingsService;
use App\Sms\SmsResult;
use App\Sms\SmsSender;
use Tests\Support\FakeSmsSender;

/** Receipt SMS, the send queue, fee reminders and refunds. Only fake test data; nothing is really sent. */
final class SmsAndRefundTest extends IntegrationTestCase
{
    private Container $c;
    /** @var array{school_id: int, branch_id: int, owner_id: int, slug: string, roles: array<string, int>} */
    private array $school;
    private int $enrolmentId;
    private FakeSmsSender $sender;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sender = new FakeSmsSender();
        $this->kernel->override(SmsSender::class, $this->sender);
        $this->school = $this->createSchool('Fake Driving School');
        $this->c = $this->actingAs($this->school['owner_id']);
        $lookups = $this->c->get(LookupRepository::class);
        $course = $this->c->get(CourseService::class)->create([
            'licence_class_id' => (string) $lookups->idFor('licence_classes', 'B2'), 'name' => 'Manual car', 'lessons' => '30', 'price' => '18,000',
        ]);
        $learner = $this->c->get(LearnerService::class)->create([
            'branch_id' => (string) $this->school['branch_id'], 'first_name' => 'Sample', 'last_name' => 'Learner', 'phone' => '0733123456',
        ]);
        $this->enrolmentId = $this->c->get(EnrolmentService::class)->create($learner['id'], [
            'course_id' => (string) $course, 'starts_on' => '2026-12-01', 'discount' => '1000',
            'payment_plan_type_id' => (string) $lookups->idFor('payment_plan_types', 'instalments'),
            'deposit' => '5000', 'instalment_count' => '3', 'due_day' => '5',
        ]);
    }

    protected function tearDown(): void
    {
        $this->kernel->override(SmsSender::class, null);
        parent::tearDown();
    }

    private function balance(): string
    {
        return (string) $this->db->value('SELECT balance FROM enrolments WHERE id = ?', [$this->enrolmentId]);
    }

    private function pay(string $amount): int
    {
        return $this->c->get(PaymentService::class)->record($this->enrolmentId, [
            'amount' => $amount,
            'payment_method_id' => (string) $this->c->get(LookupRepository::class)->idFor('payment_methods', 'cash'),
        ]);
    }

    /** Messages the fake provider got for this test's learner (the job also sends other schools' queued SMS, such as the demo school's). */
    private function sentHere(): int
    {
        return count(array_filter($this->sender->sent, static fn (array $m): bool => $m['phone'] === '254733123456'));
    }

    /** @return list<array<string, mixed>> */
    private function sms(string $type): array
    {
        return $this->db->all(
            'SELECT s.*, st.code AS status_code FROM sms_log s JOIN sms_types t ON t.id = s.sms_type_id JOIN sms_statuses st ON st.id = s.sms_status_id
             WHERE s.school_id = ? AND t.code = ? ORDER BY s.id',
            [$this->school['school_id'], $type],
        );
    }

    public function testAPaymentQueuesOneReceiptAndTheJobSendsIt(): void
    {
        $paymentId = $this->pay('5000');
        $queued = $this->sms('receipt');
        self::assertCount(1, $queued);
        self::assertSame('254733123456', $queued[0]['phone']);
        self::assertStringContainsString('We received KES 5,000 for Sample', $queued[0]['message']);
        self::assertStringContainsString('Balance KES 12,000.', $queued[0]['message']);
        self::assertSame('queued', $queued[0]['status_code']);

        $summary = $this->container()->get(SmsQueueJob::class)->run();
        self::assertMatchesRegularExpression('/^\d+ sent/', $summary);
        self::assertSame(1, $this->sentHere());
        $sent = $this->sms('receipt')[0];
        self::assertSame('sent', $sent['status_code']);
        self::assertSame('fake', $sent['provider']);
        self::assertSame('0.8000', $sent['cost']);

        // A resend adds a second message; the job doesn't send the first one again.
        $this->c->get(\App\Services\SmsService::class)->resendReceipt($paymentId);
        self::assertCount(2, $this->sms('receipt'));
        $this->container()->get(SmsQueueJob::class)->run();
        self::assertSame(2, $this->sentHere());
    }

    public function testFailedSendsAreRetriedThenGivenUp(): void
    {
        $this->pay('1000');
        $this->sender->next = new SmsResult(false, null, '0.0000', 'Fake provider is down', true);
        for ($i = 0; $i < 4; $i++) {
            $this->container()->get(SmsQueueJob::class)->run();
        }
        $row = $this->sms('receipt')[0];
        self::assertSame('failed', $row['status_code']);
        self::assertSame(3, (int) $row['attempts']);
        self::assertSame('Fake provider is down', $row['error']);
        self::assertSame(3, $this->sentHere());
    }

    public function testAMessageTakenBySomeoneElseIsNotSentTwice(): void
    {
        $this->pay('1000');
        $id = (int) $this->sms('receipt')[0]['id'];
        $log = $this->c->get(\App\Repositories\SmsLogRepository::class);
        $queued = $this->c->get(LookupRepository::class)->idFor('sms_statuses', 'queued');
        // The queue job takes the message first; an inline send that read it earlier then backs off.
        self::assertTrue($log->claim($id, 0, $queued));
        self::assertFalse($log->claim($id, 0, $queued));
        $this->db->run('UPDATE sms_log SET attempts = 0 WHERE id = ?', [$id]);
        $this->container()->get(SmsQueueJob::class)->run();
        $this->container()->get(SmsQueueJob::class)->run();
        self::assertSame(1, $this->sentHere());
    }

    public function testReceiptsCanBeSwitchedOff(): void
    {
        $this->c->get(SettingsService::class)->updateSms([
            'sms_school_name' => 'FakeDS', 'reminder_days_before' => '2', 'reminder_days_after' => '3',
        ]);
        $this->pay('1000');
        self::assertCount(0, $this->sms('receipt'));
    }

    public function testRemindersGoOutOnceBeforeAndAfterEachInstalment(): void
    {
        $reminders = $this->c->get(ReminderService::class);
        // Deposit of 5,000 is due on 1 Dec; two days before is the first reminder.
        self::assertSame(0, $reminders->run('2026-11-28'));
        self::assertSame(1, $reminders->run('2026-11-29'));
        self::assertSame(0, $reminders->run('2026-11-30'), 'The same reminder is never queued twice.');
        $due = $this->sms('reminder');
        self::assertCount(1, $due);
        self::assertStringContainsString('KES 5,000 of your Manual car fees is due on 1 Dec', $due[0]['message']);

        // Paid 6,000: the first instalment (cumulative 9,000 by 5 Jan) still has 3,000 owing.
        $this->pay('6000');
        self::assertSame(1, $reminders->run('2027-01-08'));
        $overdue = $this->sms('reminder')[1];
        self::assertStringContainsString('KES 3,000 of your Manual car fees was due on 5 Jan', $overdue['message']);

        // Fully paid up to February: nothing for the February instalment.
        $this->pay('7000');
        self::assertSame(0, $reminders->run('2027-02-03'));

        // Switched off: nothing at all.
        $this->c->get(SettingsService::class)->updateSms([
            'sms_receipts_enabled' => '1', 'reminder_days_before' => '2', 'reminder_days_after' => '3',
        ]);
        self::assertSame(0, $reminders->run('2027-03-03'));
    }

    public function testRefundsRaiseTheBalanceAndStopAtThePaymentAmount(): void
    {
        $payments = $this->c->get(PaymentService::class);
        $method = (string) $this->c->get(LookupRepository::class)->idFor('refund_methods', 'cash');
        $paymentId = $this->pay('5000');
        self::assertSame('12000.00', $this->balance());

        $payments->refund($paymentId, ['amount' => '2000', 'refund_method_id' => $method, 'reason' => 'Learner moved town']);
        self::assertSame('14000.00', $this->balance());
        self::assertSame('recorded', $this->db->value('SELECT ps.code FROM payments p JOIN payment_statuses ps ON ps.id = p.payment_status_id WHERE p.id = ?', [$paymentId]));

        try {
            $payments->refund($paymentId, ['amount' => '3000.01', 'refund_method_id' => $method, 'reason' => 'Too much']);
            self::fail('A refund above what is left on the payment should be refused.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('KES 3,000', $e->errors['amount']);
        }
        try {
            $payments->reverse($paymentId, 'Mistake');
            self::fail('A payment with refunds should not be reversible.');
        } catch (ValidationException) {
        }

        $payments->refund($paymentId, ['amount' => '3000', 'refund_method_id' => $method, 'reason' => 'Rest of it']);
        self::assertSame('17000.00', $this->balance());
        self::assertSame('refunded', $this->db->value('SELECT ps.code FROM payments p JOIN payment_statuses ps ON ps.id = p.payment_status_id WHERE p.id = ?', [$paymentId]));
        self::assertSame(2, (int) $this->db->value('SELECT COUNT(*) FROM payment_refunds WHERE payment_id = ?', [$paymentId]));
        self::assertSame(2, (int) $this->db->value("SELECT COUNT(*) FROM audit_log a JOIN audit_actions aa ON aa.id = a.audit_action_id WHERE aa.code = 'refund' AND a.subject_id = ?", [$paymentId]));
    }

    public function testRefundAndSmsPagesWork(): void
    {
        $paymentId = $this->pay('5000');
        $this->signIn($this->school['owner_id']);
        $base = '/s/' . $this->school['slug'] . '/app';
        $method = (string) $this->c->get(LookupRepository::class)->idFor('refund_methods', 'mpesa');

        $this->assertStatus(200, $this->get($base . '/payments/' . $paymentId));
        $response = $this->request('POST', $base . '/payments/' . $paymentId . '/refund', [
            'amount' => '500', 'refund_method_id' => $method, 'reference' => 'TST0000R01', 'reason' => 'Overcharged',
        ]);
        self::assertContains($response->status, [302, 303]);
        self::assertSame('12500.00', $this->balance());
        $page = $this->get($base . '/payments/' . $paymentId);
        self::assertStringContainsString('Overcharged', $page->body);

        $this->assertStatus(200, $this->get($base . '/sms'));
        $this->assertStatus(200, $this->get($base . '/sms?status=queued'));
        $this->assertStatus(200, $this->get($base . '/settings/sms'));
        $saved = $this->request('POST', $base . '/settings/sms', [
            'sms_school_name' => 'FakeDS', 'sms_receipts_enabled' => '1', 'reminders_enabled' => '1',
            'reminder_days_before' => '3', 'reminder_days_after' => '2',
        ]);
        self::assertContains($saved->status, [302, 303]);
        self::assertSame('3', $this->c->get(SettingsService::class)->all()['reminder_days_before']);

        $resend = $this->request('POST', $base . '/payments/' . $paymentId . '/receipt-sms');
        self::assertContains($resend->status, [200, 302, 303]);
        self::assertCount(2, $this->sms('receipt'));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Config;
use App\Core\ValidationException;
use App\Jobs\BillingJob;
use App\Jobs\BillingMatcherJob;
use App\Services\BillingService;
use App\Services\PlanService;
use App\Support\HttpClient;
use App\Support\LocalTime;
use Tests\Support\FakeHttpClient;

/**
 * Subscription billing end to end with fake test data and fake Daraja answers: the trial,
 * invoices issued ahead of the cover ending, SMS at cost plus margin less credit, payment by
 * Paybill account number and by STK push to the platform shortcode, duplicates, review,
 * suspension when unpaid and reopening on payment, and plan changes. No network, no real money.
 */
final class BillingTest extends LessonsTestCase
{
    private const TOKEN = 'fake-platform-callback-token-0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        $this->kernel->override(Config::class, $this->kernel->config->with([
            'PLATFORM_MPESA_SHORTCODE' => '600999',
            'PLATFORM_MPESA_SHORTCODE_TYPE' => 'paybill',
            'PLATFORM_MPESA_CONSUMER_KEY' => 'fake-platform-key',
            'PLATFORM_MPESA_CONSUMER_SECRET' => 'fake-platform-secret',
            'PLATFORM_MPESA_PASSKEY' => 'fake-platform-passkey',
            'PLATFORM_MPESA_CALLBACK_TOKEN' => self::TOKEN,
            'BILLING_SMS_MARGIN_PERCENT' => '20',
            'BILLING_GRACE_DAYS' => '7',
            'BILLING_INVOICE_DAYS_AHEAD' => '7',
            'MPESA_ALLOWED_IPS' => '',
        ]));
        $this->kernel->override(HttpClient::class, new FakeHttpClient([
            '/oauth/v1/generate' => FakeHttpClient::json(['access_token' => 'fake-token', 'expires_in' => '3599']),
            '/mpesa/stkpush/v1/processrequest' => FakeHttpClient::json(['MerchantRequestID' => 'm-bill-1', 'CheckoutRequestID' => 'ws_CO_BILL_1', 'ResponseCode' => '0', 'CustomerMessage' => 'Success']),
        ]));
        // Only this test's school is billed; any other school in the test database is left out.
        $this->db->run("UPDATE schools SET school_status_id = (SELECT id FROM school_statuses WHERE code = 'cancelled') WHERE id <> ?", [$this->school['school_id']]);
    }

    protected function tearDown(): void
    {
        $this->kernel->override(Config::class, null);
        $this->kernel->override(HttpClient::class, null);
        parent::tearDown();
    }

    private function billing(): BillingService
    {
        return $this->container()->get(BillingService::class);
    }

    /** @return array<string, mixed> */
    private function schoolRow(): array
    {
        return $this->db->one(
            'SELECT s.*, st.code AS status_code FROM schools s JOIN school_statuses st ON st.id = s.school_status_id WHERE s.id = ?',
            [$this->school['school_id']],
        ) ?? self::fail('no school');
    }

    private function trialEnds(): string
    {
        return (string) $this->schoolRow()['trial_ends_on'];
    }

    private static function day(string $date, int $days): string
    {
        return (new \DateTimeImmutable($date))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    }

    /** @return array<string, mixed> */
    private function onlyInvoice(): array
    {
        $rows = $this->db->all(
            'SELECT i.*, st.code AS status_code FROM invoices i JOIN invoice_statuses st ON st.id = i.invoice_status_id WHERE i.school_id = ? ORDER BY i.id',
            [$this->school['school_id']],
        );
        self::assertCount(1, $rows);
        return $rows[0];
    }

    private function hook(string $path, array $payload): \App\Core\Response
    {
        $session = [];
        $response = $this->kernel->handle(new \App\Core\Request('POST', $path, [], [], ['content-type' => 'application/json'], ['REMOTE_ADDR' => '196.201.214.200'], (string) json_encode($payload)), new \App\Core\Session($session));
        $this->container()->get(BillingMatcherJob::class)->run();
        return $response;
    }

    /** @return array<string, mixed> */
    private static function c2b(string $receipt, string $amount, string $account): array
    {
        return [
            'TransactionType' => 'Pay Bill', 'TransID' => $receipt, 'TransTime' => '20261216103000', 'TransAmount' => $amount,
            'BusinessShortCode' => '600999', 'BillRefNumber' => $account, 'InvoiceNumber' => '', 'OrgAccountBalance' => '',
            'ThirdPartyTransID' => '', 'MSISDN' => '254799999999', 'FirstName' => 'TEST', 'MiddleName' => '', 'LastName' => 'OWNER',
        ];
    }

    private function issueFirstInvoice(): array
    {
        self::assertSame(1, $this->billing()->issueDue(self::day($this->trialEnds(), -7)));
        return $this->onlyInvoice();
    }

    public function testANewSchoolStartsOnATrialOfTheConfiguredLength(): void
    {
        $school = $this->schoolRow();
        self::assertSame('trial', $school['status_code']);
        $today = $this->container()->get(LocalTime::class)->today();
        self::assertSame(self::day($today, 30), $school['trial_ends_on']);
        self::assertNotNull($school['phone'], 'the owner phone stands in for the school phone');
    }

    public function testTheFirstInvoiceGoesOutAWeekBeforeTheTrialEnds(): void
    {
        $ends = $this->trialEnds();
        self::assertSame(0, $this->billing()->issueDue(self::day($ends, -8)), 'too early');
        $invoice = $this->issueFirstInvoice();
        self::assertSame(0, $this->billing()->issueDue(self::day($ends, -6)), 'one invoice per period');

        self::assertSame('open', $invoice['status_code']);
        self::assertSame(self::day($ends, 1), $invoice['period_start']);
        self::assertSame(BillingService::periodEnd(self::day($ends, 1)), $invoice['period_end']);
        self::assertSame('2000.00', $invoice['total'], 'Standard is 2,000 a branch and the school has one branch');
        self::assertMatchesRegularExpression('/^INV\d{6}$/', (string) $invoice['invoice_no']);

        $sms = $this->db->one("SELECT l.* FROM sms_log l JOIN sms_types t ON t.id = l.sms_type_id WHERE l.school_id = ? AND t.code = 'billing'", [$this->school['school_id']]);
        self::assertNotNull($sms);
        self::assertStringContainsString((string) $invoice['invoice_no'], (string) $sms['message']);
        self::assertStringContainsString('Paybill 600999', (string) $sms['message']);
    }

    public function testSmsIsChargedAtCostPlusMarginLessCredit(): void
    {
        $schoolId = $this->school['school_id'];
        $this->db->run('UPDATE schools SET created_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() - 86400 * 5), $schoolId]);
        $type = $this->lookup('sms_types', 'receipt');
        $sent = $this->lookup('sms_statuses', 'sent');
        foreach ([3, 2] as $daysAgo) {
            $this->db->run(
                'INSERT INTO sms_log (school_id, sms_type_id, sms_status_id, phone, message, cost, segments, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$schoolId, $type, $sent, '254711000000', 'Fake test message', '50.0000', 2, gmdate('Y-m-d H:i:s', time() - 86400 * $daysAgo), gmdate('Y-m-d H:i:s')],
            );
        }
        $this->db->run('INSERT INTO sms_credit_entries (school_id, amount, reason) VALUES (?, ?, ?)', [$schoolId, '30.00', 'Fake test credit']);

        $invoice = $this->issueFirstInvoice();
        // 100 of SMS at cost + 20% = 120, less 30 of credit = 2,090.
        self::assertSame('2090.00', $invoice['total']);
        $lines = $this->db->all('SELECT t.code, l.amount FROM invoice_lines l JOIN invoice_line_types t ON t.id = l.invoice_line_type_id WHERE l.invoice_id = ? ORDER BY l.id', [$invoice['id']]);
        self::assertSame([['code' => 'subscription', 'amount' => '2000.00'], ['code' => 'sms', 'amount' => '120.00'], ['code' => 'sms_credit', 'amount' => '-30.00']], $lines);
        self::assertSame('0.00', (string) $this->db->value('SELECT SUM(amount) FROM sms_credit_entries WHERE school_id = ?', [$schoolId]));
    }

    public function testPaybillPaymentByInvoiceNumberPaysAndMovesTheCover(): void
    {
        $invoice = $this->issueFirstInvoice();
        $path = '/hooks/platform/' . self::TOKEN . '/c2b/confirm';
        $this->assertStatus(200, $this->hook($path, self::c2b('TST0BILL01', '2000.00', strtolower((string) $invoice['invoice_no']))));

        $after = $this->onlyInvoice();
        self::assertSame('paid', $after['status_code']);
        $school = $this->schoolRow();
        self::assertSame($invoice['period_end'], $school['paid_until']);
        self::assertSame('active', $school['status_code']);

        // Daraja sends the same confirmation again: it counts once.
        $this->hook($path, self::c2b('TST0BILL01', '2000.00', (string) $invoice['invoice_no']));
        self::assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM invoice_payments WHERE invoice_id = ?', [$invoice['id']]));
        self::assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM billing_callbacks WHERE is_duplicate = 1'));

        // The next invoice starts the day after the paid period.
        self::assertSame(1, $this->billing()->issueDue(self::day((string) $invoice['period_end'], -7)));
        self::assertSame(self::day((string) $invoice['period_end'], 1), (string) $this->db->value('SELECT MAX(period_start) FROM invoices WHERE school_id = ?', [$this->school['school_id']]));
    }

    public function testThePaybillAccountCanBeTheSchoolAddress(): void
    {
        $invoice = $this->issueFirstInvoice();
        $this->hook('/hooks/platform/' . self::TOKEN . '/c2b/confirm', self::c2b('TST0BILL02', '2000.00', $this->school['slug']));
        self::assertSame('paid', $this->onlyInvoice()['status_code']);
        self::assertSame((int) $invoice['id'], (int) $this->db->value('SELECT invoice_id FROM billing_callbacks WHERE receipt = ?', ['TST0BILL02']));
    }

    public function testAPaymentNobodyCanPlaceWaitsForReview(): void
    {
        $this->issueFirstInvoice();
        $this->hook('/hooks/platform/' . self::TOKEN . '/c2b/confirm', self::c2b('TST0BILL03', '2000.00', 'NOSUCHREF'));
        self::assertSame('open', $this->onlyInvoice()['status_code']);
        self::assertSame(1, (int) $this->db->value('SELECT needs_review FROM billing_callbacks WHERE receipt = ?', ['TST0BILL03']));
    }

    public function testAWrongTokenIsRefusedAndNothingIsSaved(): void
    {
        $response = $this->hook('/hooks/platform/not-the-real-token-not-the-real-token/c2b/confirm', self::c2b('TST0BILL04', '10.00', 'x'));
        $this->assertStatus(404, $response);
        self::assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM billing_callbacks'));
    }

    public function testTheOwnerPaysByStkFromTheSubscriptionPage(): void
    {
        $invoice = $this->issueFirstInvoice();
        $this->signIn($this->school['owner_id']);
        $page = $this->get($this->base . '/subscription');
        $this->assertStatus(200, $page);
        self::assertStringContainsString((string) $invoice['invoice_no'], $page->body);
        $this->assertStatus(200, $this->get($this->base . '/subscription/invoices/' . $invoice['id']));

        $sent = $this->request('POST', $this->base . '/subscription/invoices/' . $invoice['id'] . '/pay', ['phone' => '0711 000 222']);
        $this->assertStatus(303, $sent);
        $stk = $this->db->one('SELECT * FROM billing_stk_requests WHERE invoice_id = ?', [$invoice['id']]) ?? self::fail('no STK request');
        self::assertSame('ws_CO_BILL_1', $stk['checkout_request_id']);
        self::assertSame('2000.00', $stk['amount']);

        $this->hook('/hooks/platform/' . self::TOKEN . '/stk', ['Body' => ['stkCallback' => [
            'MerchantRequestID' => 'm-bill-1', 'CheckoutRequestID' => 'ws_CO_BILL_1', 'ResultCode' => 0, 'ResultDesc' => 'The service request is processed successfully.',
            'CallbackMetadata' => ['Item' => [
                ['Name' => 'Amount', 'Value' => 2000], ['Name' => 'MpesaReceiptNumber', 'Value' => 'TST0BILL05'],
                ['Name' => 'TransactionDate', 'Value' => 20261216103000], ['Name' => 'PhoneNumber', 'Value' => 254711000222],
            ]],
        ]]]);
        self::assertSame('paid', $this->onlyInvoice()['status_code']);
        $status = $this->get($this->base . '/subscription/stk/' . $stk['id']);
        self::assertStringContainsString('Paid', $status->body);
    }

    public function testASecondOrWrongStkResultWaitsForReview(): void
    {
        $invoice = $this->issueFirstInvoice();
        $this->signIn($this->school['owner_id']);
        $this->assertStatus(303, $this->request('POST', $this->base . '/subscription/invoices/' . $invoice['id'] . '/pay', ['phone' => '0711 000 222']));
        $result = static fn (int $amount, ?string $receipt): array => ['Body' => ['stkCallback' => [
            'MerchantRequestID' => 'm-bill-1', 'CheckoutRequestID' => 'ws_CO_BILL_1', 'ResultCode' => 0, 'ResultDesc' => 'ok',
            'CallbackMetadata' => ['Item' => array_values(array_filter([
                ['Name' => 'Amount', 'Value' => $amount], $receipt === null ? null : ['Name' => 'MpesaReceiptNumber', 'Value' => $receipt],
                ['Name' => 'TransactionDate', 'Value' => 20261216103000], ['Name' => 'PhoneNumber', 'Value' => 254711000222],
            ]))],
        ]]];
        $paymentsNow = fn (): int => (int) $this->db->value('SELECT COUNT(*) FROM invoice_payments');
        $before = $paymentsNow();

        $this->hook('/hooks/platform/' . self::TOKEN . '/stk', $result(5000, 'TST0BILL07'));
        $this->hook('/hooks/platform/' . self::TOKEN . '/stk', $result(2000, null));
        self::assertSame($before, $paymentsNow(), 'A wrong amount or a missing receipt is not credited.');
        self::assertSame('open', $this->onlyInvoice()['status_code']);

        $this->hook('/hooks/platform/' . self::TOKEN . '/stk', $result(2000, 'TST0BILL08'));
        self::assertSame('paid', $this->onlyInvoice()['status_code']);
        $this->hook('/hooks/platform/' . self::TOKEN . '/stk', $result(2000, 'TST0BILL09'));
        self::assertSame($before + 1, $paymentsNow(), 'A second success for the same request is not credited.');
        self::assertSame(3, (int) $this->db->value('SELECT COUNT(*) FROM billing_callbacks WHERE needs_review = 1 AND is_matched = 0'));
    }

    public function testAnUnpaidSchoolIsSuspendedAndReopensWhenItPays(): void
    {
        $invoice = $this->issueFirstInvoice();
        $due = (string) $invoice['due_on'];
        $job = $this->billing();
        self::assertSame(0, $job->suspendOverdue(self::day($due, 7)), 'still inside the grace days');
        self::assertSame(1, $job->remindDue($due));
        self::assertSame(1, $job->suspendOverdue(self::day($due, 8)));
        self::assertSame('suspended', $this->schoolRow()['status_code']);

        $this->signIn($this->school['owner_id']);
        $home = $this->get($this->base);
        $this->assertStatus(303, $home);
        self::assertStringEndsWith('/subscription', (string) $home->headers['Location']);
        $this->assertStatus(200, $this->get($this->base . '/subscription'));

        $clerk = $this->staff('accounts_clerk', $this->school['branch_id'], 'Clerk');
        $this->signIn($clerk);
        $blocked = $this->get($this->base . '/learners');
        $this->assertStatus(403, $blocked);
        self::assertStringContainsString('suspended', $blocked->body);

        $this->hook('/hooks/platform/' . self::TOKEN . '/c2b/confirm', self::c2b('TST0BILL06', '2000.00', (string) $invoice['invoice_no']));
        self::assertSame('active', $this->schoolRow()['status_code']);
        $this->assertStatus(200, $this->get($this->base . '/learners'));
    }

    public function testExtendingTheTrialOfASuspendedSchoolVoidsTheUnpaidInvoiceSoItStaysOpen(): void
    {
        $invoice = $this->issueFirstInvoice();
        $due = (string) $invoice['due_on'];
        self::assertSame(1, $this->billing()->suspendOverdue(self::day($due, 8)));
        self::assertSame('suspended', $this->schoolRow()['status_code']);

        $staff = $this->container()->get(\App\Services\PlatformService::class)->createStaff([
            'first_name' => 'Fake', 'last_name' => 'Staff', 'phone' => $this->uniquePhone(),
            'password' => self::PASSWORD, 'role' => 'platform_admin', 'temporary' => false,
        ]);
        $this->signIn($staff);
        $later = self::day($this->trialEnds(), 30);
        $this->assertStatus(303, $this->request('POST', '/platform/schools/' . $this->school['school_id'] . '/trial', ['trial_ends_on' => $later, 'trial_reason' => 'Fake test: owner asked for time']));
        self::assertSame('trial', $this->schoolRow()['status_code']);
        self::assertSame('void', $this->onlyInvoice()['status_code'], 'the month the trial now covers is not owed');

        // The next job run must not suspend the school again over the voided invoice.
        self::assertSame(0, $this->billing()->suspendOverdue(self::day($due, 9)));
        self::assertSame('trial', $this->schoolRow()['status_code']);

        // Billing picks up from the new trial end.
        self::assertSame(1, $this->billing()->issueDue(self::day($later, -7)));
        $periods = $this->db->all("SELECT i.period_start FROM invoices i JOIN invoice_statuses st ON st.id = i.invoice_status_id WHERE i.school_id = ? AND st.code = 'open'", [$this->school['school_id']]);
        self::assertSame([self::day($later, 1)], array_column($periods, 'period_start'));
    }

    /** @return list<array<string, mixed>> */
    private function invoices(): array
    {
        return $this->db->all(
            'SELECT i.*, st.code AS status_code FROM invoices i JOIN invoice_statuses st ON st.id = i.invoice_status_id WHERE i.school_id = ? ORDER BY i.period_start, i.id',
            [$this->school['school_id']],
        );
    }

    private function accountCredit(): string
    {
        return (string) $this->db->value('SELECT COALESCE(SUM(amount), 0) FROM account_credit_entries WHERE school_id = ?', [$this->school['school_id']]);
    }

    public function testAnOverpaymentIsCarriedForwardToTheNextInvoices(): void
    {
        $first = $this->issueFirstInvoice();
        self::assertSame('2000.00', $first['total']);
        $this->hook('/hooks/platform/' . self::TOKEN . '/c2b/confirm', self::c2b('TST0BILL31', '5000.00', (string) $first['invoice_no']));
        self::assertSame('paid', $this->onlyInvoice()['status_code']);
        self::assertSame('3000.00', $this->accountCredit(), 'the 3,000 over the bill is the school\'s credit');
        self::assertSame('5000.00', $this->onlyInvoice()['amount_paid'], 'the invoice keeps the money that came in');

        $this->signIn($this->school['owner_id']);
        $page = $this->get($this->base . '/subscription');
        $this->assertStatus(200, $page);
        self::assertStringContainsString('Paid ahead', $page->body);

        // The next month is fully paid from credit as it is issued, and the cover moves on.
        self::assertSame(1, $this->billing()->issueDue(self::day((string) $first['period_end'], -7)));
        $second = $this->invoices()[1];
        self::assertSame('paid', $second['status_code']);
        self::assertSame('0.00', $second['total']);
        self::assertSame('1000.00', $this->accountCredit());
        self::assertSame($second['period_end'], $this->schoolRow()['paid_until']);
        $line = $this->db->one("SELECT l.amount FROM invoice_lines l JOIN invoice_line_types t ON t.id = l.invoice_line_type_id WHERE l.invoice_id = ? AND t.code = 'account_credit'", [$second['id']]);
        self::assertSame('-2000.00', $line['amount'] ?? null);

        // The month after takes the last 1,000 and asks for the rest.
        self::assertSame(1, $this->billing()->issueDue(self::day((string) $second['period_end'], -7)));
        $third = $this->invoices()[2];
        self::assertSame('open', $third['status_code']);
        self::assertSame('1000.00', $third['total']);
        self::assertSame('0.00', $this->accountCredit());

        // Voiding it gives the credit back for the invoice that replaces it.
        self::assertSame(1, $this->billing()->voidUncoveredPeriods((int) $this->school['school_id'], (string) $third['period_start'], 'Fake test void', null));
        self::assertSame('1000.00', $this->accountCredit());

        $staff = $this->container()->get(\App\Services\PlatformService::class)->createStaff([
            'first_name' => 'Fake', 'last_name' => 'Staff', 'phone' => $this->uniquePhone(),
            'password' => self::PASSWORD, 'role' => 'platform_admin', 'temporary' => false,
        ]);
        $this->signIn($staff);
        $platform = $this->get('/platform/schools/' . $this->school['school_id']);
        $this->assertStatus(200, $platform);
        self::assertStringContainsString('Paid ahead', $platform->body);
        self::assertStringContainsString('Paid more than invoice ' . $first['invoice_no'], $platform->body);
    }

    public function testAnOverpaymentSettlesAnotherBillThatIsAlreadyOut(): void
    {
        $first = $this->issueFirstInvoice();
        // A second open bill (staff issued the next month early) and one payment for both.
        $this->db->run('UPDATE schools SET paid_until = ? WHERE id = ?', [$first['period_end'], $this->school['school_id']]);
        self::assertSame(1, $this->billing()->issueDue(self::day((string) $first['period_end'], -7)));
        $this->db->run('UPDATE schools SET paid_until = NULL WHERE id = ?', [$this->school['school_id']]);
        [$a, $b] = $this->invoices();
        self::assertSame(['open', 'open'], [$a['status_code'], $b['status_code']]);

        $this->hook('/hooks/platform/' . self::TOKEN . '/c2b/confirm', self::c2b('TST0BILL32', '4500.00', (string) $a['invoice_no']));
        [$a, $b] = $this->invoices();
        self::assertSame(['paid', 'paid'], [$a['status_code'], $b['status_code']], 'the extra 2,000 paid the second bill');
        self::assertSame('500.00', $this->accountCredit());
        self::assertSame($b['period_end'], $this->schoolRow()['paid_until']);
    }

    public function testTheBillingJobRunsEveryStep(): void
    {
        $summary = $this->container()->get(BillingJob::class)->run();
        self::assertStringContainsString('invoices issued', $summary);
    }

    public function testTheOwnerChangesPlanWithinTheLimits(): void
    {
        $this->actingAs($this->school['owner_id'])->get(\App\Services\BranchService::class)->create(['name' => 'Second branch']);
        $plans = $this->actingAs($this->school['owner_id'])->get(PlanService::class);
        try {
            $plans->changeOwn($this->school['school_id'], 'starter');
            self::fail('two branches do not fit Starter');
        } catch (ValidationException $e) {
            self::assertStringContainsString('allows 1 branch', $e->errors['plan']);
        }
        $this->signIn($this->school['owner_id']);
        $this->assertStatus(303, $this->request('POST', $this->base . '/subscription/plan', ['plan' => 'multi_branch']));
        self::assertSame('multi_branch', (string) $this->db->value('SELECT p.code FROM schools s JOIN plans p ON p.id = s.plan_id WHERE s.id = ?', [$this->school['school_id']]));
        self::assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM audit_log a JOIN audit_actions aa ON aa.id = a.audit_action_id WHERE aa.code = 'change_plan' AND a.school_id = ?", [$this->school['school_id']]));

        $issued = $this->issueFirstInvoice();
        self::assertSame('6000.00', $issued['total'], 'Multi-branch at 3,000 for two branches');
    }

    public function testStaffWithoutTheSubscriptionPermissionCantSeeIt(): void
    {
        $clerk = $this->staff('accounts_clerk', $this->school['branch_id'], 'Clerk');
        $this->signIn($clerk);
        $this->assertStatus(403, $this->get($this->base . '/subscription'));
    }
}

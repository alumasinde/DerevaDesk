<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Container;
use App\Core\ValidationException;
use App\Jobs\MpesaMatcherJob;
use App\Repositories\LookupRepository;
use App\Services\CourseService;
use App\Services\EnrolmentService;
use App\Services\LearnerService;
use App\Services\MpesaReviewService;
use App\Services\MpesaSettingsService;
use App\Services\StkPushService;
use App\Support\HttpClient;
use Tests\Support\FakeHttpClient;

/**
 * M-Pesa end to end with fake Daraja answers and fake test data: credentials,
 * callbacks saved raw, matching by account number and phone, duplicates,
 * the review list, STK pushes, and tenant isolation. No network.
 */
final class MpesaTest extends IntegrationTestCase
{
    private Container $c;
    /** @var array<string, mixed> */
    private array $school;
    private int $learnerId;
    private int $enrolmentId;
    private string $learnerNo;
    private FakeHttpClient $http;

    protected function setUp(): void
    {
        parent::setUp();
        $this->http = new FakeHttpClient([
            '/oauth/v1/generate' => FakeHttpClient::json(['access_token' => 'fake-token', 'expires_in' => '3599']),
            '/mpesa/stkpush/v1/processrequest' => FakeHttpClient::json(['MerchantRequestID' => 'm-1', 'CheckoutRequestID' => 'ws_CO_TEST_1', 'ResponseCode' => '0', 'CustomerMessage' => 'Success. Request accepted for processing']),
            '/mpesa/c2b/v1/registerurl' => FakeHttpClient::json(['ResponseCode' => '0', 'ResponseDescription' => 'Success']),
        ]);
        $this->kernel->override(HttpClient::class, $this->http);
        $this->school = $this->createSchool('Fake Driving School');
        $this->c = $this->actingAs($this->school['owner_id']);
        [$this->learnerId, $this->enrolmentId, $this->learnerNo] = $this->enrol($this->c, $this->school['branch_id'], '0711000001');
        $this->saveCredentials($this->c);
    }

    protected function tearDown(): void
    {
        $this->kernel->override(HttpClient::class, null);
        parent::tearDown();
    }

    /** @return array{0: int, 1: int, 2: string} learner id, enrolment id, learner number */
    private function enrol(Container $c, int $branchId, string $phone): array
    {
        $lookups = $c->get(LookupRepository::class);
        $course = $c->get(CourseService::class)->create([
            'licence_class_id' => (string) $lookups->idFor('licence_classes', 'B2'), 'name' => 'Manual car', 'lessons' => '30', 'price' => '20,000',
        ]);
        $learner = $c->get(LearnerService::class)->create([
            'branch_id' => (string) $branchId, 'first_name' => 'Test', 'last_name' => 'Payer', 'phone' => $phone,
        ]);
        $enrolment = $c->get(EnrolmentService::class)->create($learner['id'], [
            'course_id' => (string) $course, 'starts_on' => '2026-12-01',
            'payment_plan_type_id' => (string) $lookups->idFor('payment_plan_types', 'pay_as_you_go'),
        ]);
        $no = (string) $this->db->value('SELECT learner_no FROM learners WHERE id = ?', [$learner['id']]);
        return [$learner['id'], $enrolment, $no];
    }

    private function saveCredentials(Container $c, string $shortcode = '600000'): void
    {
        $lookups = $c->get(LookupRepository::class);
        $c->get(MpesaSettingsService::class)->save([
            'mpesa_environment_id' => (string) $lookups->idFor('mpesa_environments', 'sandbox'),
            'mpesa_shortcode_type_id' => (string) $lookups->idFor('mpesa_shortcode_types', 'paybill'),
            'shortcode' => $shortcode,
            'consumer_key' => 'fake-consumer-key-1234',
            'consumer_secret' => 'fake-consumer-secret',
            'passkey' => 'fake-passkey',
            'is_active' => '1',
        ]);
    }

    /** @return array{confirm: string, validate: string, stk: string} paths only */
    private function hookPaths(Container $c): array
    {
        $urls = $c->get(MpesaSettingsService::class)->callbackUrls() ?? self::fail('no urls');
        return array_map(static fn (string $u): string => (string) parse_url($u, PHP_URL_PATH), $urls);
    }

    private function hook(string $path, array $payload): \App\Core\Response
    {
        $session = [];
        $response = $this->kernel->handle(new \App\Core\Request('POST', $path, [], [], ['content-type' => 'application/json'], ['REMOTE_ADDR' => '196.201.214.200'], (string) json_encode($payload)), new \App\Core\Session($session));
        // The hook only saves; the matcher job (every minute from bin/cron) does the rest.
        $this->container()->get(MpesaMatcherJob::class)->run();
        return $response;
    }

    /** @return array<string, mixed> */
    private static function c2b(string $receipt, string $amount, string $account, string $msisdn = '254799999999', string $shortcode = '600000'): array
    {
        return [
            'TransactionType' => 'Pay Bill', 'TransID' => $receipt, 'TransTime' => '20261216103000', 'TransAmount' => $amount,
            'BusinessShortCode' => $shortcode, 'BillRefNumber' => $account, 'InvoiceNumber' => '', 'OrgAccountBalance' => '',
            'ThirdPartyTransID' => '', 'MSISDN' => $msisdn, 'FirstName' => 'TEST', 'MiddleName' => '', 'LastName' => 'PAYER',
        ];
    }

    private function balance(int $enrolmentId): string
    {
        return (string) $this->db->value('SELECT balance FROM enrolments WHERE id = ?', [$enrolmentId]);
    }

    public function testCredentialsAreEncryptedAndNeverShownBack(): void
    {
        $row = $this->db->one('SELECT * FROM mpesa_credentials WHERE school_id = ?', [$this->school['school_id']]);
        self::assertNotNull($row);
        self::assertStringStartsWith('v1:', (string) $row['consumer_secret_enc']);
        self::assertStringNotContainsString('fake-consumer-secret', (string) $row['consumer_secret_enc']);
        $summary = $this->c->get(MpesaSettingsService::class)->summary();
        self::assertSame('****1234', $summary['consumer_key_hint']);
        self::assertStringStartsWith('https://school.example.test/hooks/', $summary['urls']['confirm']);
        self::assertStringNotContainsString('mpesa', $summary['urls']['confirm']);

        // Saving again with blank secrets keeps the old ones.
        $lookups = $this->c->get(LookupRepository::class);
        $this->c->get(MpesaSettingsService::class)->save([
            'mpesa_environment_id' => (string) $lookups->idFor('mpesa_environments', 'sandbox'),
            'mpesa_shortcode_type_id' => (string) $lookups->idFor('mpesa_shortcode_types', 'paybill'),
            'shortcode' => '600000', 'consumer_key' => '', 'consumer_secret' => '', 'passkey' => '', 'is_active' => '1',
        ]);
        self::assertSame('fake-consumer-secret', $this->c->get(MpesaSettingsService::class)->credentials()?->consumerSecret);
    }

    public function testSwitchingOffNeedsNoCredentials(): void
    {
        // setUp saved active credentials; unticking "Use these details" with
        // everything else blank just flips the switch, secrets stay put.
        $this->c->get(MpesaSettingsService::class)->save(['is_active' => '']);
        $row = $this->db->one('SELECT * FROM mpesa_credentials WHERE school_id = ?', [$this->school['school_id']]);
        self::assertSame(0, (int) $row['is_active']);
        self::assertNotNull($row['consumer_secret_enc']);
        self::assertNull($this->c->get(MpesaSettingsService::class)->credentials());

        // Switching it back on still validates the fields.
        try {
            $this->c->get(MpesaSettingsService::class)->save(['is_active' => '1']);
            self::fail('Expected validation errors for an empty re-enable form.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('mpesa_environment_id', $e->errors);
        }

        // A school that never saved credentials can also submit unticked: no row, no error.
        $other = $this->createSchool('No Mpesa School');
        $this->actingAs($other['owner_id'])->get(MpesaSettingsService::class)->save(['is_active' => '']);
        self::assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM mpesa_credentials WHERE school_id = ?', [$other['school_id']]));
    }

    public function testRegisterUrlsCallsDarajaWithTheSchoolsAddresses(): void
    {
        $this->c->get(MpesaSettingsService::class)->registerUrls();
        $call = end($this->http->requests);
        self::assertStringContainsString('/mpesa/c2b/v1/registerurl', $call['url']);
        $body = json_decode((string) $call['body'], true);
        self::assertSame('600000', $body['ShortCode']);
        self::assertStringContainsString('/c2b/confirm', $body['ConfirmationURL']);
        self::assertNotNull($this->db->value('SELECT urls_registered_at FROM mpesa_credentials WHERE school_id = ?', [$this->school['school_id']]));
    }

    public function testPaybillPaymentIsSavedRawAndMatchedByAccountNumber(): void
    {
        $paths = $this->hookPaths($this->c);
        $response = $this->hook($paths['confirm'], self::c2b('TST0000001', '5000.00', strtolower($this->learnerNo)));
        $this->assertStatus(200, $response);
        self::assertSame(0, json_decode($response->body, true)['ResultCode']);

        $cb = $this->db->one('SELECT * FROM mpesa_callbacks WHERE receipt = ?', ['TST0000001']);
        self::assertNotNull($cb);
        self::assertStringContainsString('"TransID":"TST0000001"', (string) $cb['payload']);
        self::assertSame(1, (int) $cb['is_matched']);
        self::assertSame('15000.00', $this->balance($this->enrolmentId));
        $payment = $this->db->one('SELECT p.*, mm.code AS match_code, pm.code AS method_code FROM payments p JOIN match_methods mm ON mm.id = p.match_method_id JOIN payment_methods pm ON pm.id = p.payment_method_id WHERE p.mpesa_receipt = ?', ['TST0000001']);
        self::assertSame('account_number', $payment['match_code']);
        self::assertSame('mpesa_paybill', $payment['method_code']);
        // A receipt SMS is queued for the learner.
        self::assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM sms_log WHERE subject_type = 'payment' AND subject_id = ?", [$payment['id']]));
    }

    public function testTheSameReceiptTwiceIsRecordedOnce(): void
    {
        $paths = $this->hookPaths($this->c);
        $this->hook($paths['confirm'], self::c2b('TST0000002', '1000', $this->learnerNo));
        $this->hook($paths['confirm'], self::c2b('TST0000002', '1000', $this->learnerNo));
        self::assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM payments WHERE mpesa_receipt = ?', ['TST0000002']));
        self::assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM mpesa_callbacks WHERE receipt = ? AND is_duplicate = 1', ['TST0000002']));
        self::assertSame('19000.00', $this->balance($this->enrolmentId));
    }

    public function testPhoneMatchesWhenTheAccountIsWrongAndOnlyOneLearnerHasIt(): void
    {
        $paths = $this->hookPaths($this->c);
        $this->hook($paths['confirm'], self::c2b('TST0000003', '2000', 'fees', '254711000001'));
        $code = $this->db->value('SELECT mm.code FROM payments p JOIN match_methods mm ON mm.id = p.match_method_id WHERE p.mpesa_receipt = ?', ['TST0000003']);
        self::assertSame('phone', $code);
    }

    public function testUnknownMoneyWaitsForReviewAndCanBeMatchedOrDismissed(): void
    {
        $paths = $this->hookPaths($this->c);
        $this->hook($paths['confirm'], self::c2b('TST0000004', '3000', 'NOBODY'));
        $this->hook($paths['confirm'], self::c2b('TST0000005', '700', 'RENT'));
        $review = $this->db->all('SELECT id, receipt FROM mpesa_callbacks WHERE school_id = ? AND needs_review = 1 ORDER BY id', [$this->school['school_id']]);
        self::assertCount(2, $review);
        self::assertSame('20000.00', $this->balance($this->enrolmentId));

        $this->signIn($this->school['owner_id']);
        $base = '/s/' . $this->school['slug'] . '/app';
        $this->assertStatus(200, $this->get($base . '/mpesa'), 'review list');
        $this->assertStatus(200, $this->get($base . '/mpesa/' . $review[0]['id'] . '?learner=' . $this->learnerNo), 'review detail');

        $paymentId = $this->c->get(MpesaReviewService::class)->match((int) $review[0]['id'], $this->enrolmentId);
        self::assertSame('17000.00', $this->balance($this->enrolmentId));
        self::assertSame('manual', $this->db->value('SELECT mm.code FROM payments p JOIN match_methods mm ON mm.id = p.match_method_id WHERE p.id = ?', [$paymentId]));

        $this->c->get(MpesaReviewService::class)->dismiss((int) $review[1]['id'], 'Rent from the shop next door');
        self::assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM mpesa_callbacks WHERE school_id = ? AND needs_review = 1', [$this->school['school_id']]));
        self::assertSame(2, (int) $this->db->value("SELECT COUNT(*) FROM audit_log a JOIN audit_actions aa ON aa.id = a.audit_action_id WHERE a.school_id = ? AND aa.code IN ('match', 'dismiss')", [$this->school['school_id']]));

        // Undo the match: balance back up, payment reversed, code free again, back on the list.
        $this->c->get(MpesaReviewService::class)->unmatch($paymentId, 'Wrong learner');
        self::assertSame('20000.00', $this->balance($this->enrolmentId));
        self::assertNull($this->db->value('SELECT mpesa_receipt FROM payments WHERE id = ?', [$paymentId]));
        self::assertSame(1, (int) $this->db->value('SELECT needs_review FROM mpesa_callbacks WHERE id = ?', [$review[0]['id']]));
        $this->c->get(MpesaReviewService::class)->match((int) $review[0]['id'], $this->enrolmentId);
        self::assertSame('17000.00', $this->balance($this->enrolmentId));
    }

    public function testPaymentToAnotherShortcodeWaitsForReview(): void
    {
        $paths = $this->hookPaths($this->c);
        $this->hook($paths['confirm'], self::c2b('TST0000006', '500', $this->learnerNo, '254799999999', '999999'));
        self::assertSame(1, (int) $this->db->value('SELECT needs_review FROM mpesa_callbacks WHERE receipt = ?', ['TST0000006']));
    }

    public function testBadTokenWrongShapeAndBlockedSenderAreRefused(): void
    {
        $this->assertStatus(404, $this->hook('/hooks/' . str_repeat('a', 40) . '/c2b/confirm', self::c2b('TST0000007', '1', 'X')));
        $paths = $this->hookPaths($this->c);
        $this->assertStatus(400, $this->hook($paths['confirm'], ['hello' => 'world']));
        self::assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM mpesa_callbacks WHERE receipt = ?', ['TST0000007']));

        // Validation always accepts and is stored, but places no money.
        $response = $this->hook($paths['validate'], self::c2b('TST0000008', '100', $this->learnerNo));
        $this->assertStatus(200, $response);
        self::assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM payments WHERE mpesa_receipt = ?', ['TST0000008']));

        $kernel = \App\Core\Kernel::create(self::basePath(), $this->kernel->config->with(['MPESA_ALLOWED_IPS' => '196.201.214.1']), $this->db);
        $session = [];
        $response = $kernel->handle(new \App\Core\Request('POST', $paths['confirm'], [], [], ['content-type' => 'application/json'], ['REMOTE_ADDR' => '10.0.0.9'], (string) json_encode(self::c2b('TST0000009', '1', 'X'))), new \App\Core\Session($session));
        self::assertSame(403, $response->status);
    }

    public function testStkPushRecordsThePaymentWhenMpesaConfirms(): void
    {
        $stkId = $this->c->get(StkPushService::class)->push($this->enrolmentId, ['phone' => '0711000001', 'amount' => '2500']);
        $body = json_decode((string) end($this->http->requests)['body'], true);
        self::assertSame(2500, $body['Amount']);
        self::assertSame('254711000001', $body['PartyA']);
        self::assertSame('CustomerPayBillOnline', $body['TransactionType']);
        self::assertSame($this->learnerNo, $body['AccountReference']);

        $paths = $this->hookPaths($this->c);
        $this->hook($paths['stk'], ['Body' => ['stkCallback' => [
            'MerchantRequestID' => 'm-1', 'CheckoutRequestID' => 'ws_CO_TEST_1', 'ResultCode' => 0, 'ResultDesc' => 'The service request is processed successfully.',
            'CallbackMetadata' => ['Item' => [
                ['Name' => 'Amount', 'Value' => 2500], ['Name' => 'MpesaReceiptNumber', 'Value' => 'TST000000A'],
                ['Name' => 'TransactionDate', 'Value' => 20261216104500], ['Name' => 'PhoneNumber', 'Value' => 254711000001],
            ]],
        ]]]);
        $stk = $this->db->one('SELECT r.*, s.code FROM mpesa_stk_requests r JOIN mpesa_stk_statuses s ON s.id = r.mpesa_stk_status_id WHERE r.id = ?', [$stkId]);
        self::assertSame('paid', $stk['code']);
        self::assertNotNull($stk['payment_id']);
        self::assertSame('17500.00', $this->balance($this->enrolmentId));
        self::assertSame('2026-12-16 07:45:00', $this->db->value('SELECT paid_at FROM payments WHERE id = ?', [$stk['payment_id']]));

        $this->signIn($this->school['owner_id']);
        $base = '/s/' . $this->school['slug'] . '/app';
        $this->assertStatus(200, $this->get($base . '/enrolments/' . $this->enrolmentId . '/stk'), 'stk page');
        $this->assertStatus(200, $this->get($base . '/stk/' . $stkId), 'stk status');
    }

    /** @return array<string, mixed> */
    private static function stkSuccess(string $checkoutId, int $amount, string $receipt): array
    {
        return ['Body' => ['stkCallback' => [
            'MerchantRequestID' => 'm-1', 'CheckoutRequestID' => $checkoutId, 'ResultCode' => 0, 'ResultDesc' => 'The service request is processed successfully.',
            'CallbackMetadata' => ['Item' => [
                ['Name' => 'Amount', 'Value' => $amount], ['Name' => 'MpesaReceiptNumber', 'Value' => $receipt],
                ['Name' => 'TransactionDate', 'Value' => 20261216104500], ['Name' => 'PhoneNumber', 'Value' => 254711000001],
            ]],
        ]]];
    }

    public function testAnStkRequestIsCreditedOnceAndOnlyForTheAmountAsked(): void
    {
        $stkId = $this->c->get(StkPushService::class)->push($this->enrolmentId, ['phone' => '0711000001', 'amount' => '2500']);
        $stk = $this->hookPaths($this->c)['stk'];
        $this->hook($stk, self::stkSuccess('ws_CO_TEST_1', 2500, 'TST000000A'));
        self::assertSame('17500.00', $this->balance($this->enrolmentId));

        // A second success for the same request, with another receipt, is not credited.
        $this->hook($stk, self::stkSuccess('ws_CO_TEST_1', 2500, 'TST000000B'));
        self::assertSame('17500.00', $this->balance($this->enrolmentId));
        self::assertSame(1, (int) $this->db->value("SELECT needs_review FROM mpesa_callbacks WHERE receipt = 'TST000000B'"));

        // Nor is a success whose amount differs from the request.
        $this->http->responses['/mpesa/stkpush/v1/processrequest'] = FakeHttpClient::json(['MerchantRequestID' => 'm-2', 'CheckoutRequestID' => 'ws_CO_TEST_2', 'ResponseCode' => '0', 'CustomerMessage' => 'ok']);
        $this->c->get(StkPushService::class)->push($this->enrolmentId, ['phone' => '0711000001', 'amount' => '100']);
        $this->hook($stk, self::stkSuccess('ws_CO_TEST_2', 9000, 'TST000000C'));
        self::assertSame('17500.00', $this->balance($this->enrolmentId));
        self::assertSame(1, (int) $this->db->value("SELECT needs_review FROM mpesa_callbacks WHERE receipt = 'TST000000C'"));
        self::assertSame('paid', $this->db->value('SELECT s.code FROM mpesa_stk_requests r JOIN mpesa_stk_statuses s ON s.id = r.mpesa_stk_status_id WHERE r.id = ?', [$stkId]));
    }

    public function testCancelledStkPlacesNoMoney(): void
    {
        $stkId = $this->c->get(StkPushService::class)->push($this->enrolmentId, ['phone' => '0711000001', 'amount' => '1000']);
        $this->hook($this->hookPaths($this->c)['stk'], ['Body' => ['stkCallback' => [
            'MerchantRequestID' => 'm-1', 'CheckoutRequestID' => 'ws_CO_TEST_1', 'ResultCode' => 1032, 'ResultDesc' => 'Request cancelled by user',
        ]]]);
        self::assertSame('failed', $this->db->value('SELECT s.code FROM mpesa_stk_requests r JOIN mpesa_stk_statuses s ON s.id = r.mpesa_stk_status_id WHERE r.id = ?', [$stkId]));
        self::assertSame('20000.00', $this->balance($this->enrolmentId));
    }

    public function testStkRefusesPartShillingsAndMoreThanTheBalance(): void
    {
        foreach (['10.50', '25000'] as $amount) {
            try {
                $this->c->get(StkPushService::class)->push($this->enrolmentId, ['phone' => '0711000001', 'amount' => $amount]);
                self::fail('Expected a validation error for ' . $amount);
            } catch (ValidationException $e) {
                self::assertArrayHasKey('amount', $e->errors);
            }
        }
    }

    public function testMatcherJobRetriesCallbacksSavedButNotProcessed(): void
    {
        $lookups = $this->c->get(LookupRepository::class);
        $this->db->run('INSERT INTO mpesa_callbacks (school_id, mpesa_callback_type_id, payload, receipt, amount, account_ref, phone, shortcode, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
            $this->school['school_id'], $lookups->idFor('mpesa_callback_types', 'c2b_confirmation'), '{}', 'TST000000B', '1500.00', $this->learnerNo, '254700000000', '600000', gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s'),
        ]);
        $summary = $this->container()->get(MpesaMatcherJob::class)->run();
        self::assertStringContainsString('1 matched', $summary);
        self::assertSame('18500.00', $this->balance($this->enrolmentId));
    }

    public function testCallbacksStayInsideTheirSchoolAndPermissionsAreChecked(): void
    {
        $other = $this->createSchool('Other Fake School');
        $oc = $this->actingAs($other['owner_id']);
        [, $otherEnrolment, $otherNo] = $this->enrol($oc, $other['branch_id'], '0722000002');
        $this->saveCredentials($oc, '600111');

        // A payment to the other school's URL with this school's learner number doesn't touch this school.
        $this->hook($this->hookPaths($oc)['confirm'], self::c2b('TST000000C', '800', $this->learnerNo, '254799999999', '600111'));
        self::assertSame('20000.00', $this->balance($this->enrolmentId));
        self::assertSame((int) $other['school_id'], (int) $this->db->value('SELECT school_id FROM mpesa_callbacks WHERE receipt = ?', ['TST000000C']));

        // This school's staff can't open the other school's callback.
        $otherCallback = (int) $this->db->value('SELECT id FROM mpesa_callbacks WHERE receipt = ?', ['TST000000C']);
        $this->signIn($this->school['owner_id']);
        $this->assertStatus(404, $this->get('/s/' . $this->school['slug'] . '/app/mpesa/' . $otherCallback));

        // A role without the M-Pesa permissions gets 403.
        $userId = $this->actingAs($this->school['owner_id'])->get(\App\Services\StaffService::class)->create([
            'first_name' => 'No', 'last_name' => 'Money', 'phone' => '0799' . random_int(100000, 999999),
            'branch_id' => 'all', 'role_id' => (string) $this->school['roles']['instructor'],
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ]);
        $this->db->run('UPDATE users SET must_change_password = 0 WHERE id = ?', [$userId]);
        $this->signIn($userId);
        $base = '/s/' . $this->school['slug'] . '/app';
        $this->assertStatus(403, $this->get($base . '/mpesa'));
        $this->assertStatus(403, $this->get($base . '/settings/mpesa'));
        $this->assertStatus(403, $this->get($base . '/enrolments/' . $this->enrolmentId . '/stk'));
        // Learner numbers repeat across schools, so the payment went to the other school's own learner.
        self::assertSame($this->learnerNo, $otherNo);
        self::assertSame('19200.00', $this->balance($otherEnrolment));
    }
}

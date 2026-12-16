<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Support\HttpClient;
use App\Services\MpesaSettingsService;
use App\Sms\SmsSender;
use Tests\Support\FakeHttpClient;
use Tests\Support\FakeSmsSender;

/** The learner's own link: SMS link, one-time code, balance, lessons and paying by STK push. */
final class LearnerLinkTest extends LessonsTestCase
{
    private FakeSmsSender $sender;
    private FakeHttpClient $http;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sender = new FakeSmsSender();
        $this->kernel->override(SmsSender::class, $this->sender);
        $this->http = new FakeHttpClient([
            '/oauth/v1/generate' => FakeHttpClient::json(['access_token' => 'fake-token', 'expires_in' => '3599']),
            '/mpesa/stkpush/v1/processrequest' => FakeHttpClient::json(['MerchantRequestID' => 'm-1', 'CheckoutRequestID' => 'ws_CO_TEST_9', 'ResponseCode' => '0', 'CustomerMessage' => 'Success']),
            '/mpesa/c2b/v1/registerurl' => FakeHttpClient::json(['ResponseCode' => '0', 'ResponseDescription' => 'Success']),
        ]);
        $this->kernel->override(HttpClient::class, $this->http);
    }

    protected function tearDown(): void
    {
        $this->kernel->override(SmsSender::class, null);
        $this->kernel->override(HttpClient::class, null);
        parent::tearDown();
    }

    private function mpesa(): void
    {
        $this->actingAs($this->school['owner_id'])->get(MpesaSettingsService::class)->save([
            'mpesa_environment_id' => (string) $this->lookup('mpesa_environments', 'sandbox'),
            'mpesa_shortcode_type_id' => (string) $this->lookup('mpesa_shortcode_types', 'paybill'),
            'shortcode' => '600000', 'consumer_key' => 'fake-consumer-key-1234', 'consumer_secret' => 'fake-consumer-secret',
            'passkey' => 'fake-passkey', 'is_active' => '1',
        ]);
    }

    private function sendLink(int $learnerId): string
    {
        $this->sessionData = [];
        $this->signIn($this->school['owner_id']);
        $before = count($this->sender->sent);
        $this->assertStatus(303, $this->request('POST', $this->base . '/learners/' . $learnerId . '/link'));
        self::assertCount($before + 1, $this->sender->sent);
        self::assertSame(1, preg_match('~/s/' . preg_quote($this->school['slug'], '~') . '/l/([a-f0-9]{64})~', end($this->sender->sent)['message'], $m));
        $this->sessionData = [];
        return $m[1];
    }

    private function lastCode(): string
    {
        self::assertSame(1, preg_match('/code is (\d{6})/', end($this->sender->sent)['message'], $m));
        return $m[1];
    }

    public function testLearnerOpensTheirLinkWithACodeAndPays(): void
    {
        $this->mpesa();
        $enrolmentId = $this->enrolment('B2', 'Ann');
        $learnerId = (int) $this->db->value('SELECT learner_id FROM enrolments WHERE id = ?', [$enrolmentId]);
        $phone = (string) $this->db->value('SELECT phone FROM learners WHERE id = ?', [$learnerId]);
        $otherEnrolment = $this->enrolment('B2', 'Ben');

        $token = $this->sendLink($learnerId);
        self::assertSame(hash('sha256', $token), $this->db->value('SELECT token_hash FROM learner_links WHERE learner_id = ? AND deleted_at IS NULL', [$learnerId]));
        $log = (string) $this->db->value("SELECT message FROM sms_log WHERE subject_type = 'learner_link' ORDER BY id DESC LIMIT 1");
        self::assertStringNotContainsString($token, $log, 'The SMS log keeps no live token.');
        $url = '/s/' . $this->school['slug'] . '/l/' . $token;

        $page = $this->get($url);
        $this->assertStatus(200, $page);
        self::assertStringContainsString('Send me a code', $page->body);
        self::assertStringNotContainsString('Ann Learner', $page->body);
        self::assertStringNotContainsString('Balance', $page->body);
        $this->assertStatus(404, $this->get('/s/' . $this->school['slug'] . '/l/' . str_repeat('ab', 32)));
        $elsewhere = $this->createSchool('Other School');
        $this->assertStatus(404, $this->get('/s/' . $elsewhere['slug'] . '/l/' . $token));
        $this->assertStatus(403, $this->request('POST', $url . '/pay/' . $enrolmentId, ['amount' => '1000']), 'No paying before the code.');

        $this->assertStatus(303, $this->request('POST', $url . '/code'));
        $code = $this->lastCode();
        self::assertSame($phone, end($this->sender->sent)['phone']);
        self::assertStringNotContainsString($code, (string) $this->db->value("SELECT message FROM sms_log WHERE subject_type = 'learner_link' ORDER BY id DESC LIMIT 1"));
        $again = $this->request('POST', $url . '/code');
        $this->assertStatus(422, $again);
        self::assertStringContainsString('less than a minute ago', $again->body);

        $wrong = $this->request('POST', $url . '/verify', ['code' => $code === '000000' ? '111111' : '000000']);
        $this->assertStatus(422, $wrong);
        self::assertStringContainsString('4 tries left', $wrong->body);
        self::assertSame(1, (int) $this->db->value('SELECT code_attempts FROM learner_links WHERE token_hash = ?', [hash('sha256', $token)]));

        $this->assertStatus(303, $this->request('POST', $url . '/verify', ['code' => $code]));
        $open = $this->get($url);
        $this->assertStatus(200, $open);
        self::assertStringContainsString('Hi Ann', $open->body);
        self::assertStringContainsString('20,000', $open->body);
        self::assertStringContainsString('0 done, 20 left', $open->body);
        self::assertStringContainsString('Pay with M-Pesa', $open->body);
        self::assertStringNotContainsString('Ben', $open->body);

        $tooMuch = $this->request('POST', $url . '/pay/' . $enrolmentId, ['amount' => '30000']);
        $this->assertStatus(422, $tooMuch);
        self::assertStringContainsString('more than the balance', $tooMuch->body);
        $this->assertStatus(404, $this->request('POST', $url . '/pay/' . $otherEnrolment, ['amount' => '1000']), "Not someone else's enrolment.");
        $this->assertStatus(303, $this->request('POST', $url . '/pay/' . $enrolmentId, ['amount' => '1500']));
        $stk = $this->db->one('SELECT * FROM mpesa_stk_requests WHERE enrolment_id = ? ORDER BY id DESC LIMIT 1', [$enrolmentId]);
        self::assertNotNull($stk);
        self::assertSame($phone, $stk['phone'], 'Always the phone on file.');
        self::assertSame('1500.00', $stk['amount']);
        self::assertNull($stk['requested_by_user_id']);

        // The page closes after 30 minutes in this browser.
        foreach (array_keys($this->sessionData) as $key) {
            if (str_starts_with((string) $key, 'learner_link.')) {
                $this->sessionData[$key] = time() - 1;
            }
        }
        self::assertStringContainsString('Send me a code', $this->get($url)->body);

        // A new link ends the old one.
        $this->sendLink($learnerId);
        $this->assertStatus(404, $this->get($url));
    }

    public function testCodesRunOutAndStaffNeedThePermission(): void
    {
        $enrolmentId = $this->enrolment('B2', 'Ann');
        $learnerId = (int) $this->db->value('SELECT learner_id FROM enrolments WHERE id = ?', [$enrolmentId]);
        $token = $this->sendLink($learnerId);
        $url = '/s/' . $this->school['slug'] . '/l/' . $token;
        $this->assertStatus(303, $this->request('POST', $url . '/code'));
        $code = $this->lastCode();

        $this->db->run('UPDATE learner_links SET code_attempts = 5 WHERE token_hash = ?', [hash('sha256', $token)]);
        $locked = $this->request('POST', $url . '/verify', ['code' => $code]);
        $this->assertStatus(422, $locked);
        self::assertStringContainsString('Too many wrong tries', $locked->body);

        $this->db->run('UPDATE learner_links SET code_attempts = 0, code_expires_at = ? WHERE token_hash = ?', [gmdate('Y-m-d H:i:s', time() - 1), hash('sha256', $token)]);
        $expired = $this->request('POST', $url . '/verify', ['code' => $code]);
        $this->assertStatus(422, $expired);
        self::assertStringContainsString('expired', $expired->body);

        $this->signIn($this->school['owner_id']);
        $log = $this->get($this->base . '/sms');
        $this->assertStatus(200, $log, 'SMS log');
        self::assertStringNotContainsString($code, $log->body);
        self::assertStringContainsString('One-time sign-in code (hidden).', $log->body);

        $clerk = $this->staff('accounts_clerk', $this->school['branch_id'], 'Clerk');
        $this->sessionData = [];
        $this->signIn($clerk);
        $this->assertStatus(403, $this->request('POST', $this->base . '/learners/' . $learnerId . '/link'));
    }
}

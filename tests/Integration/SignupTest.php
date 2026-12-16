<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Config;
use App\Jobs\BillingJob;
use App\Sms\SmsSender;
use App\Sms\SmsResult;
use Tests\Support\FakeSmsSender;

/**
 * Public sign-up with an SMS code, and the set-up checklist after it. All names and numbers are made up;
 * SMS go to a fake sender.
 */
final class SignupTest extends IntegrationTestCase
{
    private FakeSmsSender $sender;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sender = new FakeSmsSender();
        $this->kernel->override(SmsSender::class, $this->sender);
    }

    protected function tearDown(): void
    {
        $this->kernel->override(SmsSender::class, null);
        $this->kernel->override(Config::class, null);
        parent::tearDown();
    }

    /** @return array<string, string> */
    private function form(array $overrides = []): array
    {
        static $n = 0;
        $n++;
        return $overrides + [
            'school_name' => 'Fake Signup Driving School',
            'town' => 'Faketown',
            'plan_id' => (string) $this->db->value("SELECT id FROM plans WHERE code = 'standard'"),
            'first_name' => 'Fakey',
            'last_name' => 'Owner',
            'phone' => '0799' . str_pad((string) (random_int(100, 999) * 10 + $n % 10), 6, '0', STR_PAD_LEFT),
            'email' => '',
            'password' => 'fake-password-123',
            'password_confirmation' => 'fake-password-123',
            'accept_terms' => '1',
        ];
    }

    private function lastCode(): string
    {
        $last = end($this->sender->sent);
        self::assertNotFalse($last, 'No SMS was sent.');
        self::assertSame(1, preg_match('/code is (\d{6})/', $last['message'], $m));
        return $m[1];
    }

    private function signupId(): int
    {
        return (int) $this->sessionData['signup_id'];
    }

    public function testASchoolSignsUpWithAnSmsCodeAndLandsInSetUp(): void
    {
        $this->assertStatus(200, $this->get('/signup'));
        self::assertStringContainsString('Start a free trial', $this->get('/login')->body);

        $form = $this->form();
        $response = $this->request('POST', '/signup', $form);
        $this->assertStatus(303, $response);
        self::assertSame('/signup/confirm', $response->headers['Location']);
        self::assertCount(1, $this->sender->sent);
        self::assertSame('254' . substr($form['phone'], 1), $this->sender->sent[0]['phone']);
        $code = $this->lastCode();
        $page = $this->get('/signup/confirm');
        $this->assertStatus(200, $page);
        self::assertStringContainsString('Enter your code', $page->body);
        // Nothing is made before the code is right.
        self::assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM users WHERE phone = ?", ['254' . substr($form['phone'], 1)]));

        $wrong = $code === '000000' ? '111111' : '000000';
        $bad = $this->request('POST', '/signup/confirm', ['code' => $wrong]);
        $this->assertStatus(422, $bad);
        self::assertStringContainsString('4 tries left', $bad->body);

        $signupId = $this->signupId();
        $ok = $this->request('POST', '/signup/confirm', ['code' => $code]);
        $this->assertStatus(303, $ok);
        $school = $this->db->one("SELECT s.*, p.code AS plan_code, st.code AS status_code FROM schools s JOIN plans p ON p.id = s.plan_id JOIN school_statuses st ON st.id = s.school_status_id WHERE s.name = ? ORDER BY s.id DESC LIMIT 1", [$form['school_name']]);
        self::assertNotNull($school);
        self::assertSame('/s/' . $school['slug'] . '/app/setup', $ok->headers['Location']);
        self::assertSame('standard', $school['plan_code']);
        self::assertSame('trial', $school['status_code']);
        self::assertNotNull($school['trial_ends_on']);
        self::assertNull($school['setup_completed_at']);
        self::assertSame('Faketown', $this->db->value('SELECT town FROM branches WHERE school_id = ?', [$school['id']]));
        self::assertArrayNotHasKey('signup_id', $this->sessionData);
        $signup = $this->db->one('SELECT * FROM signups WHERE id = ?', [$signupId]);
        self::assertNotNull($signup['completed_at']);
        self::assertSame('', $signup['password_hash']);
        self::assertNull($signup['code_hash']);
        self::assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM audit_log a JOIN audit_actions x ON x.id = a.audit_action_id WHERE x.code = 'signup' AND a.school_id = ?", [$school['id']]));
        // The owner accepted the terms and privacy policy on the form; both versions are on record, and a copy went by SMS.
        $accepted = $this->db->all('SELECT t.code, a.version FROM legal_acceptances a JOIN legal_document_types t ON t.id = a.legal_document_type_id WHERE a.school_id = ? ORDER BY t.code', [$school['id']]);
        self::assertSame([['code' => 'privacy', 'version' => 'draft'], ['code' => 'terms', 'version' => 'draft']], $accepted);
        self::assertSame('0', (string) $this->db->value('SELECT marketing_opt_in FROM users WHERE school_id = ?', [$school['id']]));
        self::assertStringContainsString('/terms', end($this->sender->sent)['message']);

        // The owner is signed in and sees the checklist; the dashboard points to it.
        $setup = $this->get('/s/' . $school['slug'] . '/app/setup');
        $this->assertStatus(200, $setup);
        self::assertStringContainsString('0 of 4 steps done', $setup->body);
        self::assertStringContainsString('Finish setting up your school', $this->get('/s/' . $school['slug'] . '/app')->body);

        // The new password works for the next sign-in.
        $this->sessionData = [];
        $login = $this->request('POST', '/login', ['identifier' => $form['phone'], 'password' => $form['password']]);
        $this->assertStatus(303, $login);
    }

    public function testTheFormIsCheckedBeforeAnyCodeGoesOut(): void
    {
        $school = $this->createSchool();
        $ownerPhone = (string) $this->db->value('SELECT phone FROM users WHERE id = ?', [$school['owner_id']]);
        $taken = $this->request('POST', '/signup', $this->form(['phone' => '0' . substr($ownerPhone, 3)]));
        $this->assertStatus(422, $taken);
        self::assertStringContainsString('already has an account', $taken->body);

        $this->assertStatus(422, $this->request('POST', '/signup', $this->form(['password_confirmation' => 'something-else-1'])));
        $this->assertStatus(422, $this->request('POST', '/signup', $this->form(['password' => 'short', 'password_confirmation' => 'short'])));
        $this->assertStatus(422, $this->request('POST', '/signup', $this->form(['school_name' => ''])));
        $this->assertStatus(422, $this->request('POST', '/signup', $this->form(['phone' => '12345'])));
        $this->assertStatus(422, $this->request('POST', '/signup', $this->form(['plan_id' => '999'])));
        $unticked = $this->request('POST', '/signup', $this->form(['accept_terms' => '']));
        $this->assertStatus(422, $unticked);
        self::assertStringContainsString('Tick the box to accept', $unticked->body);
        self::assertSame([], $this->sender->sent);
        // Without a sign-up in the session, the code page sends people back to the form.
        $this->assertStatus(303, $this->get('/signup/confirm'));
    }

    public function testCodesExpireRunOutAndCanBeSentAgain(): void
    {
        $this->assertStatus(303, $this->request('POST', '/signup', $this->form()));
        $id = $this->signupId();

        // A new code at most once a minute.
        $soon = $this->request('POST', '/signup/resend');
        $this->assertStatus(422, $soon);
        self::assertStringContainsString('less than a minute', $soon->body);

        $this->db->run('UPDATE signups SET last_code_sent_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() - 120), $id]);
        $this->assertStatus(303, $this->request('POST', '/signup/resend'));
        self::assertCount(2, $this->sender->sent);
        $first = $this->sender->sent[0]['message'];
        $code = $this->lastCode();

        // An old code expires.
        $this->db->run('UPDATE signups SET code_expires_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() - 1), $id]);
        $expired = $this->request('POST', '/signup/confirm', ['code' => $code]);
        $this->assertStatus(422, $expired);
        self::assertStringContainsString('expired', $expired->body);

        // Five wrong tries lock the code.
        $this->db->run('UPDATE signups SET last_code_sent_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() - 120), $id]);
        $this->assertStatus(303, $this->request('POST', '/signup/resend'));
        $code = $this->lastCode();
        $wrong = $code === '000000' ? '111111' : '000000';
        for ($i = 0; $i < 5; $i++) {
            $this->request('POST', '/signup/confirm', ['code' => $wrong]);
        }
        $locked = $this->request('POST', '/signup/confirm', ['code' => $code]);
        $this->assertStatus(422, $locked);
        self::assertStringContainsString('Too many wrong tries', $locked->body);

        // Three codes per sign-up at most.
        $this->db->run('UPDATE signups SET last_code_sent_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() - 120), $id]);
        $last = $this->request('POST', '/signup/resend');
        $this->assertStatus(422, $last);
        self::assertStringContainsString('last code', $last->body);
        self::assertNotSame($first, $this->sender->sent[1]['message']);
        self::assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM schools WHERE name = ?', ['Fake Signup Driving School']));
    }

    public function testAFailedSmsSaysSoAndTheSameNameGetsItsOwnAddress(): void
    {
        $this->sender->next = new SmsResult(false, null, '0.0000', 'fake outage', true);
        $failed = $this->request('POST', '/signup', $this->form());
        $this->assertStatus(422, $failed);
        self::assertStringContainsString("couldn&#039;t send the SMS", $failed->body);
        $this->sender->next = null;

        $slugs = [];
        foreach ([1, 2] as $_) {
            $this->sessionData = [];
            $this->assertStatus(303, $this->request('POST', '/signup', $this->form(['school_name' => 'Fake Twin School'])));
            $done = $this->request('POST', '/signup/confirm', ['code' => $this->lastCode()]);
            $this->assertStatus(303, $done);
            $slugs[] = explode('/', $done->headers['Location'])[2];
        }
        self::assertSame('fake-twin-school', $slugs[0] === 'fake-twin-school' ? $slugs[0] : preg_replace('/-\d+$/', '', $slugs[0]));
        self::assertNotSame($slugs[0], $slugs[1]);
        self::assertSame($slugs[0] . '-2', $slugs[1]);
    }

    public function testSignUpCanBeSwitchedOffAndOldSignupsAreCleared(): void
    {
        $this->kernel->override(Config::class, $this->kernel->config->with(['SIGNUP_ENABLED' => 'false']));
        $this->assertStatus(404, $this->get('/signup'));
        $this->assertStatus(404, $this->request('POST', '/signup', $this->form()));
        $this->kernel->override(Config::class, null);

        $this->assertStatus(303, $this->request('POST', '/signup', $this->form()));
        $this->db->run('UPDATE signups SET created_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() - 49 * 3600), $this->signupId()]);
        $summary = $this->container()->get(BillingJob::class)->run();
        self::assertStringContainsString('1 old sign-ups cleared', $summary);
        self::assertNull($this->db->one('SELECT id FROM signups WHERE id = ?', [$this->signupId()]));
    }

    public function testTheSetUpChecklistAddsCoursesAndCanBeFinished(): void
    {
        $school = $this->container()->get(\App\Services\SchoolService::class)->create([
            'name' => 'Fake Setup School', 'slug' => 'fake-setup-' . random_int(1000, 9999), 'setup_done' => false,
            'owner' => ['first_name' => 'Fakey', 'last_name' => 'Setup', 'phone' => '0798' . random_int(100000, 999999), 'password' => self::PASSWORD],
        ]);
        $base = '/s/' . $school['slug'] . '/app';
        $this->signIn($school['owner_id']);
        $b2 = (string) $this->db->value("SELECT id FROM licence_classes WHERE code = 'B2'");
        $a2 = (string) $this->db->value("SELECT id FROM licence_classes WHERE code = 'A2'");

        $this->assertStatus(422, $this->request('POST', $base . '/setup/courses', []));
        $bad = $this->request('POST', $base . '/setup/courses', ['classes' => [$b2, $a2], 'price' => [$b2 => '15000', $a2 => 'lots']]);
        $this->assertStatus(422, $bad);
        self::assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM courses WHERE school_id = ?', [$school['school_id']]));

        $this->assertStatus(303, $this->request('POST', $base . '/setup/courses', ['classes' => [$b2, $a2], 'price' => [$b2 => '15000', $a2 => '8000'], 'lessons' => [$b2 => '20']]));
        $courses = $this->db->all('SELECT c.name, c.price, c.lessons FROM courses c WHERE c.school_id = ? ORDER BY c.price DESC', [$school['school_id']]);
        self::assertCount(2, $courses);
        self::assertSame('15000.00', (string) $courses[0]['price']);
        self::assertSame(20, (int) $courses[0]['lessons']);
        self::assertStringContainsString('1 of 4 steps done', $this->get($base . '/setup')->body);

        // A branch manager has no set-up checklist.
        $managerRole = $school['roles']['branch_manager'];
        $manager = $this->actingAs($school['owner_id'])->get(\App\Services\StaffService::class)->create([
            'first_name' => 'Fake', 'last_name' => 'Manager', 'phone' => '0797' . random_int(100000, 999999),
            'role_id' => (string) $managerRole, 'branch_id' => (string) $school['branch_id'], 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ]);
        $this->db->run('UPDATE users SET must_change_password = 0 WHERE id = ?', [$manager]);
        $this->signIn($manager);
        $this->assertStatus(403, $this->get($base . '/setup'));
        self::assertStringNotContainsString('Finish setting up', $this->get($base)->body);

        $this->signIn($school['owner_id']);
        $this->assertStatus(303, $this->request('POST', $base . '/setup/finish'));
        self::assertNotNull($this->db->value('SELECT setup_completed_at FROM schools WHERE id = ?', [$school['school_id']]));
        self::assertStringNotContainsString('Finish setting up', $this->get($base)->body);
        $this->assertStatus(303, $this->request('POST', $base . '/setup/reopen'));
        self::assertNull($this->db->value('SELECT setup_completed_at FROM schools WHERE id = ?', [$school['school_id']]));
    }
}

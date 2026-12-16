<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\BillingService;
use App\Core\HttpException;
use App\Services\PlatformAccessService;
use App\Services\PlatformService;

/**
 * The platform portal with fake staff and schools: who gets in, what each platform role
 * can do, trials, suspension, support notes, the read-only support view, invoices and
 * payments by hand, health and maintenance mode.
 */
final class PlatformTest extends LessonsTestCase
{
    protected function tearDown(): void
    {
        @unlink(self::basePath() . '/storage/maintenance');
        parent::tearDown();
    }

    private function platformUser(string $role = 'platform_admin', bool $temporary = false): int
    {
        return $this->container()->get(PlatformService::class)->createStaff([
            'first_name' => 'Fake', 'last_name' => 'Staff', 'phone' => $this->uniquePhone(),
            'password' => self::PASSWORD, 'role' => $role, 'temporary' => $temporary,
        ]);
    }

    /** @return array<string, mixed> */
    private function schoolRow(): array
    {
        return $this->db->one(
            'SELECT s.*, st.code AS status_code FROM schools s JOIN school_statuses st ON st.id = s.school_status_id WHERE s.id = ?',
            [$this->school['school_id']],
        ) ?? self::fail('no school');
    }

    private function platformAudit(string $action): int
    {
        return (int) $this->db->value(
            'SELECT COUNT(*) FROM audit_log a JOIN audit_actions aa ON aa.id = a.audit_action_id WHERE a.school_id IS NULL AND aa.code = ?',
            [$action],
        );
    }

    public function testPlatformStaffSignInToThePortalAndSchoolStaffCannotFindIt(): void
    {
        $id = $this->platformUser();
        $phone = (string) $this->db->value('SELECT phone FROM users WHERE id = ?', [$id]);
        $response = $this->request('POST', '/login', ['identifier' => '0' . substr($phone, 3), 'password' => self::PASSWORD]);
        $this->assertStatus(303, $response);
        self::assertSame('/platform', $response->headers['Location']);
        foreach (['/platform', '/platform/schools', '/platform/schools/' . $this->school['school_id'], '/platform/plans', '/platform/invoices', '/platform/payments', '/platform/health', '/platform/audit', '/platform/account/password'] as $page) {
            $this->assertStatus(200, $this->get($page), $page);
        }
        $this->assertStatus(303, $this->get('/login'));
        self::assertSame('/platform', $this->get('/')->headers['Location']);

        // A school owner gets a 404, and platform staff can't open a school without the support view.
        $this->signIn($this->school['owner_id']);
        $this->assertStatus(404, $this->get('/platform'));
        $this->assertStatus(404, $this->get('/platform/schools'));
        $this->signIn($id);
        $this->assertStatus(404, $this->get($this->base));
    }

    public function testATemporaryPasswordMustBeChangedFirst(): void
    {
        $this->signIn($this->platformUser('platform_support', true));
        $response = $this->get('/platform/schools');
        $this->assertStatus(303, $response);
        self::assertSame('/platform/account/password', $response->headers['Location']);
        $response = $this->request('POST', '/platform/account/password', ['current_password' => self::PASSWORD, 'password' => 'a brand new fake password', 'password_confirmation' => 'a brand new fake password']);
        $this->assertStatus(303, $response);
        $this->assertStatus(200, $this->get('/platform/schools'));
    }

    public function testEachPlatformRoleSeesOnlyItsPages(): void
    {
        $id = $this->school['school_id'];
        $this->signIn($this->platformUser('platform_support'));
        $this->assertStatus(200, $this->get('/platform/schools/' . $id));
        $this->assertStatus(403, $this->get('/platform/invoices'));
        $this->assertStatus(403, $this->get('/platform/health'));
        $this->assertStatus(403, $this->request('POST', '/platform/schools/' . $id . '/suspend', ['suspend_reason' => 'Fake test reason']));
        $this->assertStatus(403, $this->request('POST', '/platform/schools/' . $id . '/plan', ['plan' => 'starter']));
        $menu = $this->get('/platform')->body;
        self::assertStringNotContainsString('/platform/invoices', $menu);

        $this->signIn($this->platformUser('platform_billing'));
        $this->assertStatus(200, $this->get('/platform/invoices'));
        $this->assertStatus(200, $this->get('/platform/payments'));
        $this->assertStatus(403, $this->get('/platform/audit'));
        $this->assertStatus(403, $this->request('POST', '/platform/schools/' . $id . '/support'));
        $this->assertStatus(403, $this->request('POST', '/platform/schools/' . $id . '/suspend', ['suspend_reason' => 'Fake test reason']));
        $this->assertStatus(303, $this->request('POST', '/platform/schools/' . $id . '/plan', ['plan' => 'starter']));
    }

    public function testExtendATrialSuspendAndReopenASchool(): void
    {
        $id = $this->school['school_id'];
        $this->signIn($this->platformUser());
        $old = (string) $this->schoolRow()['trial_ends_on'];
        $later = (new \DateTimeImmutable($old))->modify('+14 days')->format('Y-m-d');

        $this->assertStatus(422, $this->request('POST', '/platform/schools/' . $id . '/trial', ['trial_ends_on' => $old, 'trial_reason' => 'Fake test']));
        $this->assertStatus(303, $this->request('POST', '/platform/schools/' . $id . '/trial', ['trial_ends_on' => $later, 'trial_reason' => 'Owner asked for more time']));
        self::assertSame($later, $this->schoolRow()['trial_ends_on']);
        self::assertSame(1, $this->platformAudit('extend_trial'));

        $this->assertStatus(422, $this->request('POST', '/platform/schools/' . $id . '/suspend', ['suspend_reason' => '']));
        $this->assertStatus(303, $this->request('POST', '/platform/schools/' . $id . '/suspend', ['suspend_reason' => 'Fake test suspension']));
        self::assertSame('suspended', $this->schoolRow()['status_code']);
        self::assertSame(0, (int) $this->schoolRow()['suspended_by_billing']);
        self::assertSame(1, $this->platformAudit('suspend'));

        $this->assertStatus(303, $this->request('POST', '/platform/schools/' . $id . '/reactivate', ['why' => 'Fake test reopen']));
        self::assertSame('trial', $this->schoolRow()['status_code']);
        self::assertSame(1, $this->platformAudit('reactivate'));
        $this->assertStatus(200, $this->get('/platform/schools/' . $id));
    }

    public function testEditDetailsNotesAndSmsCredit(): void
    {
        $id = $this->school['school_id'];
        $this->signIn($this->platformUser());
        $this->assertStatus(200, $this->get('/platform/schools/' . $id . '/edit'));
        $this->assertStatus(303, $this->request('POST', '/platform/schools/' . $id, ['name' => 'Renamed Fake School', 'phone' => '0700000777', 'email' => 'office@example.test']));
        self::assertSame('Renamed Fake School', $this->schoolRow()['name']);
        self::assertSame('254700000777', $this->schoolRow()['phone']);

        $this->assertStatus(303, $this->request('POST', '/platform/schools/' . $id . '/notes', ['body' => 'Fake note: owner called about receipts.']));
        $page = $this->get('/platform/schools/' . $id)->body;
        self::assertStringContainsString('owner called about receipts', $page);
        $noteId = (int) $this->db->value('SELECT id FROM support_notes WHERE school_id = ?', [$id]);
        $this->assertStatus(303, $this->request('POST', '/platform/notes/' . $noteId . '/delete'));
        self::assertNotNull($this->db->value('SELECT deleted_at FROM support_notes WHERE id = ?', [$noteId]));

        $this->assertStatus(303, $this->request('POST', '/platform/schools/' . $id . '/credit', ['amount' => '500', 'reason' => 'Fake goodwill credit']));
        $this->assertStatus(422, $this->request('POST', '/platform/schools/' . $id . '/credit', ['amount' => '-900', 'reason' => 'Too much']));
        self::assertSame('500.00', (string) $this->db->value('SELECT SUM(amount) FROM sms_credit_entries WHERE school_id = ?', [$id]));
    }

    public function testTheSupportViewIsReadOnlyAndAudited(): void
    {
        $id = $this->school['school_id'];
        $this->signIn($this->platformUser('platform_support'));
        $response = $this->request('POST', '/platform/schools/' . $id . '/support');
        $this->assertStatus(303, $response);
        self::assertSame($this->base, $response->headers['Location']);

        foreach (['', '/learners', '/payments', '/diary', '/staff', '/settings', '/subscription'] as $page) {
            $this->assertStatus(200, $this->get($this->base . $page), $page);
        }
        self::assertStringContainsString('End support view', $this->get($this->base . '/learners')->body);
        // Forms are refused, and pages that need a sensitive or change permission are closed.
        $this->assertStatus(403, $this->request('POST', $this->base . '/learners', ['first_name' => 'Fake', 'last_name' => 'Learner']));
        $this->assertStatus(403, $this->get($this->base . '/learners/new'));
        $this->assertStatus(403, $this->get($this->base . '/audit'));
        self::assertSame(1, (int) $this->db->value(
            "SELECT COUNT(*) FROM audit_log a JOIN audit_actions aa ON aa.id = a.audit_action_id WHERE a.school_id = ? AND aa.code = 'impersonate_start'",
            [$id],
        ));

        $this->assertStatus(303, $this->request('POST', '/platform/support/end'));
        $this->assertStatus(404, $this->get($this->base));
        self::assertSame(1, $this->platformAudit('impersonate_end'));

        // Another school can't be opened with the session of the first.
        $other = $this->createSchool('Other Fake School');
        $this->sessionData[PlatformService::SUPPORT_SESSION_KEY] = $id;
        $this->assertStatus(404, $this->get('/s/' . $other['slug'] . '/app'));
    }

    public function testInvoicesPaidAndVoidedByHandAndPaymentsPlacedFromReview(): void
    {
        $id = $this->school['school_id'];
        $this->signIn($this->platformUser());
        $this->db->run("UPDATE schools SET school_status_id = (SELECT id FROM school_statuses WHERE code = 'cancelled') WHERE id <> ?", [$id]);

        $this->assertStatus(303, $this->request('POST', '/platform/schools/' . $id . '/invoice'));
        $invoice = $this->db->one('SELECT * FROM invoices WHERE school_id = ?', [$id]) ?? self::fail('no invoice');
        $this->assertStatus(200, $this->get('/platform/invoices/' . $invoice['id']));
        $this->assertStatus(200, $this->get('/platform/invoices?q=' . $invoice['invoice_no']));

        $cash = $this->lookup('payment_methods', 'cash');
        $this->assertStatus(422, $this->request('POST', '/platform/invoices/' . $invoice['id'] . '/payments', ['payment_method_id' => (string) $cash, 'amount' => '']));
        $this->assertStatus(303, $this->request('POST', '/platform/invoices/' . $invoice['id'] . '/payments', ['payment_method_id' => (string) $cash, 'amount' => '1000', 'reference' => 'FAKE-CASH-1']));
        self::assertSame('1000.00', (string) $this->db->value('SELECT amount_paid FROM invoices WHERE id = ?', [$invoice['id']]));
        // Money on it: it can't be voided.
        $this->assertStatus(422, $this->request('POST', '/platform/invoices/' . $invoice['id'] . '/void', ['reason' => 'Fake test']));

        // A payment the matcher could not place, put on the invoice by hand.
        $c2b = $this->lookup('mpesa_callback_types', 'c2b_confirmation');
        $this->db->run(
            "INSERT INTO billing_callbacks (mpesa_callback_type_id, payload, receipt, amount, account_ref, payer_name, needs_review, processed_at)
             VALUES (?, '{}', 'TSTPLAT001', ?, 'WRONGREF', 'TEST PAYER', 1, NOW())",
            [$c2b, number_format((float) $invoice['total'] - 1000, 2, '.', '')],
        );
        $callbackId = (int) $this->db->lastInsertId();
        self::assertStringContainsString('TSTPLAT001', $this->get('/platform/payments')->body);
        $this->assertStatus(422, $this->request('POST', '/platform/payments/' . $callbackId . '/match', ['invoice_no' => 'NOPE0001']));
        $this->assertStatus(303, $this->request('POST', '/platform/payments/' . $callbackId . '/match', ['invoice_no' => $invoice['invoice_no']]));
        self::assertSame('paid', (string) $this->db->value('SELECT ist.code FROM invoices i JOIN invoice_statuses ist ON ist.id = i.invoice_status_id WHERE i.id = ?', [$invoice['id']]));
        self::assertSame(1, $this->platformAudit('match'));

        // The next invoice, voided with nothing paid.
        $this->assertStatus(303, $this->request('POST', '/platform/schools/' . $id . '/invoice'));
        $next = (int) $this->db->value('SELECT MAX(id) FROM invoices WHERE school_id = ?', [$id]);
        $this->assertStatus(303, $this->request('POST', '/platform/invoices/' . $next . '/void', ['reason' => 'Fake test void']));
        self::assertSame('void', (string) $this->db->value('SELECT ist.code FROM invoices i JOIN invoice_statuses ist ON ist.id = i.invoice_status_id WHERE i.id = ?', [$next]));
        self::assertNotNull($this->container()->get(BillingService::class));
    }

    public function testPlansCanBeEdited(): void
    {
        $this->signIn($this->platformUser());
        $plan = $this->db->one("SELECT * FROM plans WHERE code = 'starter'") ?? self::fail('no plan');
        $this->assertStatus(200, $this->get('/platform/plans/' . $plan['id'] . '/edit'));
        $this->assertStatus(422, $this->request('POST', '/platform/plans/' . $plan['id'], ['name' => '', 'price_per_branch' => '1500']));
        $this->assertStatus(303, $this->request('POST', '/platform/plans/' . $plan['id'], [
            'name' => 'Starter', 'price_per_branch' => '1750', 'max_branches' => '1', 'max_vehicles' => '3', 'is_active' => '1',
        ]));
        self::assertSame('1750.00', (string) $this->db->value('SELECT price_per_branch FROM plans WHERE id = ?', [$plan['id']]));
    }

    public function testMaintenanceModeClosesSchoolsButNotThePortalOrCallbacks(): void
    {
        $admin = $this->platformUser();
        $this->signIn($admin);
        $this->assertStatus(303, $this->request('POST', '/platform/maintenance', ['on' => '1']));
        self::assertFileExists(self::basePath() . '/storage/maintenance');
        self::assertSame(1, $this->platformAudit('maintenance'));

        $this->assertStatus(200, $this->get('/platform/health'));
        $this->assertStatus(200, $this->get('/health'));
        $this->assertStatus(303, $this->get('/login'));
        $this->signIn($this->school['owner_id']);
        $this->assertStatus(503, $this->get($this->base));
        $this->assertStatus(503, $this->get('/s/' . $this->school['slug'] . '/l/fake-token'));

        $this->signIn($admin);
        $this->assertStatus(303, $this->request('POST', '/platform/maintenance', ['on' => '0']));
        self::assertFileDoesNotExist(self::basePath() . '/storage/maintenance');
        $this->signIn($this->school['owner_id']);
        $this->assertStatus(200, $this->get($this->base));
    }

    public function testHealthFlagsLateJobsAndStuckSms(): void
    {
        $this->signIn($this->platformUser());
        $this->db->run('DELETE FROM job_runs');
        $body = $this->get('/platform/health')->body;
        self::assertStringContainsString('Late', $body);
        self::assertStringContainsString('Never', $body);
    }

    private function asPlatform(int $userId): \App\Core\Container
    {
        $c = $this->container();
        $user = $c->get(\App\Repositories\UserRepository::class)->findForSessionAcrossSchools($userId) ?? self::fail('no user');
        $c->get(\App\Core\Auth::class)->login($user, $c->get(\App\Services\PermissionLoader::class)->forUser($user));
        return $c;
    }

    public function testPlatformStaffCannotTakeOverAColleagueWithMoreAccess(): void
    {
        $admin = $this->platformUser();
        $helper = $this->platformUser('platform_support');
        $support = $this->platformUser('platform_support');
        $roleId = $this->asPlatform($admin)->get(PlatformAccessService::class)->createRole([
            'name' => 'Team helper',
            'permissions' => array_map('strval', array_column($this->db->all("SELECT id FROM permissions WHERE code IN ('platform.staff.view', 'platform.staff.deactivate', 'platform.staff.reset_password')"), 'id')),
        ]);
        $this->asPlatform($admin)->get(PlatformAccessService::class)->assignRole($helper, $roleId);
        $asHelper = $this->asPlatform($helper)->get(PlatformAccessService::class);

        $asHelper->resetPassword($support, 'Another-pass-123', 'Another-pass-123');
        $hash = $this->db->value('SELECT password_hash FROM users WHERE id = ?', [$admin]);
        foreach (['reset' => fn () => $asHelper->resetPassword($admin, 'Taken-over-123', 'Taken-over-123'), 'switch off' => fn () => $asHelper->setActive($admin, false)] as $what => $attempt) {
            try {
                $attempt();
                self::fail('A helper could ' . $what . ' the platform admin.');
            } catch (\App\Core\ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame($hash, $this->db->value('SELECT password_hash FROM users WHERE id = ?', [$admin]));
    }
}

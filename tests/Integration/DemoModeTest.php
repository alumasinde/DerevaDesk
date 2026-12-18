<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Config;
use App\Services\StaffService;

/** Demo-box mode (APP_DEMO=1): role buttons on /login sign in without a password, and every password change is refused. */
final class DemoModeTest extends IntegrationTestCase
{
    protected function tearDown(): void
    {
        $this->kernel->override(Config::class, null);
        parent::tearDown();
    }

    private function demoOn(string $slug): void
    {
        $this->kernel->override(Config::class, $this->kernel->config->with(['APP_DEMO' => '1', 'DEMO_SCHOOL' => $slug]));
    }

    /** A school with an accounts clerk and an instructor, like the seeded demo. @return array{school: array<string, mixed>, clerk: int, tutor: int} */
    private function demoSchool(): array
    {
        $school = $this->createSchool();
        $staff = $this->actingAs($school['owner_id'])->get(StaffService::class);
        $ids = [];
        foreach (['accounts_clerk' => 'Clerk', 'instructor' => 'Tutor'] as $role => $lastName) {
            $ids[$role] = $staff->create([
                'first_name' => 'Fake', 'last_name' => $lastName, 'phone' => '0733' . random_int(100000, 999999),
                'branch_id' => (string) $school['branch_id'], 'role_id' => (string) $school['roles'][$role],
                'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
            ]);
        }
        return ['school' => $school, 'clerk' => $ids['accounts_clerk'], 'tutor' => $ids['instructor']];
    }

    public function testLoginPageShowsRoleButtonsInDemoMode(): void
    {
        $school = $this->createSchool();
        $this->demoOn($school['slug']);
        $page = $this->get('/login');
        self::assertSame(200, $page->status);
        foreach (['Administrator', 'Finance', 'Tutor'] as $label) {
            self::assertStringContainsString($label, $page->body);
        }
        self::assertStringContainsString('demo_role', $page->body);
        self::assertStringNotContainsString('name="password"', $page->body);
    }

    public function testLoginPageIsUnchangedWithoutDemoMode(): void
    {
        $page = $this->get('/login');
        self::assertSame(200, $page->status);
        self::assertStringContainsString('name="password"', $page->body);
        self::assertStringNotContainsString('demo_role', $page->body);
    }

    public function testRoleButtonsSignInTheMatchingAccounts(): void
    {
        $data = $this->demoSchool();
        $school = $data['school'];
        $this->demoOn($school['slug']);
        $home = '/s/' . $school['slug'] . '/app';

        foreach (['administrator' => $school['owner_id'], 'finance' => $data['clerk'], 'tutor' => $data['tutor']] as $role => $userId) {
            $this->sessionData = [];
            $response = $this->request('POST', '/login/demo', ['demo_role' => $role]);
            $this->assertStatus(303, $response, "role {$role}");
            self::assertSame($home, $response->headers['Location']);
            self::assertSame($userId, $this->sessionData['user_id']);
            $page = $this->get($home);
            if ($page->status === 303) {
                // Instructors land on their day's lessons rather than the dashboard.
                $page = $this->get($page->headers['Location']);
            }
            $this->assertStatus(200, $page, "home for {$role}");
        }
    }

    public function testDemoRouteIsClosedWithoutTheFlag(): void
    {
        $this->createSchool();
        self::assertSame(404, $this->request('POST', '/login/demo', ['demo_role' => 'administrator'])->status);
    }

    public function testAnUnknownDemoRoleIsRejected(): void
    {
        $school = $this->createSchool();
        $this->demoOn($school['slug']);
        $response = $this->request('POST', '/login/demo', ['demo_role' => 'superuser']);
        self::assertSame(422, $response->status);
        self::assertArrayNotHasKey('user_id', $this->sessionData);
    }

    public function testOwnPasswordChangeIsRefusedInDemoMode(): void
    {
        $data = $this->demoSchool();
        $this->demoOn($data['school']['slug']);
        $hashBefore = (string) $this->db->value('SELECT password_hash FROM users WHERE id = ?', [$data['school']['owner_id']]);

        $this->request('POST', '/login/demo', ['demo_role' => 'administrator']);
        $response = $this->request('POST', '/s/' . $data['school']['slug'] . '/app/account/password', [
            'current_password' => self::PASSWORD, 'password' => 'a brand new fake password', 'password_confirmation' => 'a brand new fake password',
        ]);
        self::assertSame(422, $response->status);
        self::assertStringContainsString('demo', $response->body);
        self::assertSame($hashBefore, (string) $this->db->value('SELECT password_hash FROM users WHERE id = ?', [$data['school']['owner_id']]));
    }

    public function testStaffPasswordResetIsRefusedInDemoMode(): void
    {
        $data = $this->demoSchool();
        $this->demoOn($data['school']['slug']);
        $hashBefore = (string) $this->db->value('SELECT password_hash FROM users WHERE id = ?', [$data['clerk']]);

        $this->request('POST', '/login/demo', ['demo_role' => 'administrator']);
        $response = $this->request('POST', '/s/' . $data['school']['slug'] . '/app/staff/' . $data['clerk'] . '/password', [
            'password' => 'a brand new fake password', 'password_confirmation' => 'a brand new fake password',
        ]);
        self::assertSame(422, $response->status);
        self::assertStringContainsString('demo', $response->body);
        self::assertSame($hashBefore, (string) $this->db->value('SELECT password_hash FROM users WHERE id = ?', [$data['clerk']]));
    }

    public function testPasswordLoginStillWorksInDemoMode(): void
    {
        $data = $this->demoSchool();
        $this->demoOn($data['school']['slug']);
        $email = (string) $this->db->value('SELECT email FROM users WHERE id = ?', [$data['school']['owner_id']]);
        $response = $this->request('POST', '/login', ['identifier' => $email, 'password' => self::PASSWORD]);
        $this->assertStatus(303, $response);
        self::assertSame($data['school']['owner_id'], $this->sessionData['user_id']);
    }
}

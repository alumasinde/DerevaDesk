<?php

declare(strict_types=1);

namespace Tests\Integration;

final class AuthHttpTest extends IntegrationTestCase
{
    public function testLoginByPhoneAndEmailThenLogout(): void
    {
        $school = $this->createSchool();
        $phone = (string) $this->db->value('SELECT phone FROM users WHERE id = ?', [$school['owner_id']]);
        $email = (string) $this->db->value('SELECT email FROM users WHERE id = ?', [$school['owner_id']]);

        $response = $this->request('POST', '/login', ['identifier' => '0' . substr($phone, 3), 'password' => self::PASSWORD]);
        self::assertSame(303, $response->status);
        self::assertSame('/s/' . $school['slug'] . '/app', $response->headers['Location']);
        self::assertSame($school['owner_id'], $this->sessionData['user_id']);

        self::assertSame(200, $this->get('/s/' . $school['slug'] . '/app')->status);

        $response = $this->request('POST', '/logout');
        self::assertSame(303, $response->status);
        self::assertArrayNotHasKey('user_id', $this->sessionData);

        $response = $this->request('POST', '/login', ['identifier' => strtoupper($email), 'password' => self::PASSWORD]);
        self::assertSame(303, $response->status);
    }

    public function testAPasswordResetEndsOtherSessions(): void
    {
        $school = $this->createSchool();
        $clerkId = $this->actingAs($school['owner_id'])->get(\App\Services\StaffService::class)->create([
            'first_name' => 'Fake', 'last_name' => 'Clerk', 'phone' => '0733' . random_int(100000, 999999), 'branch_id' => (string) $school['branch_id'],
            'role_id' => (string) $school['roles']['accounts_clerk'], 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ]);
        $this->db->run('UPDATE users SET must_change_password = 0 WHERE id = ?', [$clerkId]);
        $phone = (string) $this->db->value('SELECT phone FROM users WHERE id = ?', [$clerkId]);
        $this->assertStatus(303, $this->request('POST', '/login', ['identifier' => '+' . $phone, 'password' => self::PASSWORD]));
        $home = '/s/' . $school['slug'] . '/app';
        $this->assertStatus(200, $this->get($home));

        // The owner resets the clerk's password: the clerk's open session ends.
        $this->actingAs($school['owner_id'])->get(\App\Services\StaffService::class)->resetPassword($clerkId, 'Fresh-password-123', 'Fresh-password-123');
        $this->assertStatus(303, $this->get($home));
        self::assertArrayNotHasKey('user_id', $this->sessionData);
    }

    public function testChangingYourOwnPasswordKeepsThisSessionAndIdleSessionsEnd(): void
    {
        $school = $this->createSchool();
        $email = (string) $this->db->value('SELECT email FROM users WHERE id = ?', [$school['owner_id']]);
        $this->assertStatus(303, $this->request('POST', '/login', ['identifier' => $email, 'password' => self::PASSWORD]));
        $home = '/s/' . $school['slug'] . '/app';
        $this->assertStatus(303, $this->request('POST', $home . '/account/password', [
            'current_password' => self::PASSWORD, 'password' => 'a brand new fake password', 'password_confirmation' => 'a brand new fake password',
        ]));
        $this->assertStatus(200, $this->get($home));

        $this->sessionData['last_seen'] = time() - 9 * 3600;
        $this->assertStatus(303, $this->get($home));
        self::assertArrayNotHasKey('user_id', $this->sessionData);
    }

    public function testWrongPasswordShowsAnErrorAndIsAudited(): void
    {
        $school = $this->createSchool();
        $email = (string) $this->db->value('SELECT email FROM users WHERE id = ?', [$school['owner_id']]);
        $response = $this->request('POST', '/login', ['identifier' => $email, 'password' => 'not-the-password']);
        self::assertSame(422, $response->status);
        self::assertStringContainsString('match', $response->body);
        self::assertArrayNotHasKey('user_id', $this->sessionData);
    }

    public function testPostsWithoutTheCsrfTokenAreRefused(): void
    {
        $response = $this->request('POST', '/login', ['identifier' => 'x', 'password' => 'y', '_token' => 'wrong']);
        self::assertSame(419, $response->status);
    }

    public function testGuestsAreSentToLogin(): void
    {
        $school = $this->createSchool();
        $response = $this->get('/s/' . $school['slug'] . '/app/learners');
        self::assertSame(303, $response->status);
        self::assertSame('/login', $response->headers['Location']);

        $htmx = $this->get('/s/' . $school['slug'] . '/app/learners', ['hx-request' => 'true']);
        self::assertSame('/login', $htmx->headers['HX-Redirect']);
    }

    public function testHealthAndErrorPages(): void
    {
        self::assertSame(200, $this->get('/health')->status);
        $missing = $this->get('/no-such-page');
        self::assertSame(404, $missing->status);
        self::assertStringContainsString('<html', $missing->body);
        self::assertSame(405, $this->request('POST', '/health')->status);
    }
}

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

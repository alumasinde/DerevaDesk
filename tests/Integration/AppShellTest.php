<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Request;
use App\Services\StaffService;

/** The signed-in shell: side menu with icons, the remembered collapsed state and permission-gated links. */
final class AppShellTest extends IntegrationTestCase
{
    public function testTheMenuStartsExpandedAndIsDrawnCollapsedFromTheCookie(): void
    {
        $school = $this->createSchool();
        $this->signIn($school['owner_id']);
        $base = '/s/' . $school['slug'] . '/app';

        $page = $this->get($base);
        $this->assertStatus(200, $page, 'dashboard');
        self::assertStringContainsString('data-nav="expanded"', $page->body);
        self::assertStringContainsString('id="side-nav"', $page->body);
        self::assertStringContainsString('data-nav-toggle', $page->body);
        self::assertStringContainsString('aria-current="page"', $page->body, 'The dashboard link is marked as the current page.');
        self::assertMatchesRegularExpression('#<a href="' . preg_quote($base, '#') . '/learners"[^>]*>\s*<svg#', $page->body, 'Menu links carry an icon.');

        $collapsed = $this->get($base, ['cookie' => 'other=1; dd_nav=collapsed']);
        self::assertStringContainsString('data-nav="collapsed"', $collapsed->body);
        self::assertStringContainsString('aria-expanded="false"', $collapsed->body);
    }

    public function testMenuLinksAndGroupsFollowPermissions(): void
    {
        $school = $this->createSchool();
        $clerk = $this->actingAs($school['owner_id'])->get(StaffService::class)->create([
            'first_name' => 'Staff', 'last_name' => 'Clerk', 'phone' => '0711' . random_int(100000, 999999),
            'branch_id' => (string) $school['branch_id'], 'role_id' => (string) $school['roles']['accounts_clerk'],
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ]);
        $this->db->run('UPDATE users SET must_change_password = 0 WHERE id = ?', [$clerk]);
        $this->signIn($clerk);
        $base = '/s/' . $school['slug'] . '/app';

        $page = $this->get($base . '/payments');
        $this->assertStatus(200, $page, 'payments');
        self::assertStringContainsString('title="Payments"', $page->body);
        self::assertStringNotContainsString('title="Roles"', $page->body, 'A clerk does not see Roles.');
        self::assertStringNotContainsString('>Admin</p>', $page->body, 'A group with no links the clerk may open is left out.');
    }

    public function testCookieReadsOneNamedValue(): void
    {
        $request = new Request('GET', '/', [], [], ['cookie' => 'dd_navx=1; dd_nav=collapsed; x=%20y']);
        self::assertSame('collapsed', $request->cookie('dd_nav'));
        self::assertSame(' y', $request->cookie('x'));
        self::assertNull($request->cookie('missing'));
        self::assertNull((new Request('GET', '/'))->cookie('dd_nav'));
    }
}

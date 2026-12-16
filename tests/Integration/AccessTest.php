<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\HttpException;
use App\Core\ValidationException;
use App\Services\BranchService;
use App\Services\LearnerService;
use App\Services\RoleService;
use App\Services\StaffService;

/** Tenant isolation, branch scoping and the rules that keep role editing safe. */
final class AccessTest extends IntegrationTestCase
{
    private static int $phone = 0;

    /** @param array{school_id: int, branch_id: int, owner_id: int, slug: string, roles: array<string, int>} $school */
    private function staff(array $school, string $role, ?int $branchId): int
    {
        $n = 100000 + (++self::$phone) * 7 + random_int(0, 6);
        return $this->actingAs($school['owner_id'])->get(StaffService::class)->create([
            'first_name' => 'Staff', 'last_name' => 'Member' . strtr((string) $n, '0123456789', 'abcdefghij'), 'phone' => '0711' . $n,
            'branch_id' => $branchId === null ? 'all' : (string) $branchId, 'role_id' => (string) $school['roles'][$role],
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ]);
    }

    private function learner(int $actorId, int $branchId, string $first = 'Sample'): int
    {
        return $this->actingAs($actorId)->get(LearnerService::class)->create([
            'branch_id' => (string) $branchId, 'first_name' => $first, 'last_name' => 'Learner',
            'phone' => '0722' . random_int(100000, 999999),
        ])['id'];
    }

    public function testASchoolCannotSeeAnotherSchool(): void
    {
        $a = $this->createSchool('School A');
        $b = $this->createSchool('School B');
        $learnerB = $this->learner($b['owner_id'], $b['branch_id'], 'OnlyInB');

        $this->signIn($a['owner_id']);
        self::assertSame(404, $this->get('/s/' . $b['slug'] . '/app')->status, 'Other school slugs look missing.');
        self::assertSame(404, $this->get('/s/' . $a['slug'] . '/app/learners/' . $learnerB)->status, 'Other school ids look missing.');
        $list = $this->get('/s/' . $a['slug'] . '/app/learners?q=OnlyInB');
        self::assertSame(200, $list->status);
        self::assertStringContainsString('No learners found', $list->body);

        $this->expectException(HttpException::class);
        $this->actingAs($a['owner_id'])->get(LearnerService::class)->find($learnerB);
    }

    public function testBranchStaffOnlySeeTheirBranch(): void
    {
        $school = $this->createSchool();
        $other = $this->actingAs($school['owner_id'])->get(BranchService::class)->create(['name' => 'Second branch']);
        $clerk = $this->staff($school, 'accounts_clerk', $school['branch_id']);
        $this->db->run('UPDATE users SET must_change_password = 0 WHERE id = ?', [$clerk]);
        $mine = $this->learner($school['owner_id'], $school['branch_id'], 'Mine');
        $theirs = $this->learner($school['owner_id'], $other, 'Theirs');

        $this->signIn($clerk);
        $base = '/s/' . $school['slug'] . '/app';
        self::assertSame(200, $this->get($base . '/learners/' . $mine)->status);
        self::assertSame(404, $this->get($base . '/learners/' . $theirs)->status);
        $list = $this->get($base . '/learners');
        self::assertStringContainsString('Mine', $list->body);
        self::assertStringNotContainsString('Theirs', $list->body);

        self::assertSame(403, $this->get($base . '/roles')->status);
        self::assertSame(403, $this->get($base . '/settings')->status);
        self::assertSame(403, $this->request('POST', $base . '/learners', ['first_name' => 'X', 'last_name' => 'Y'])->status);
    }

    public function testNewStaffMustChangeTheirPasswordFirst(): void
    {
        $school = $this->createSchool();
        $clerk = $this->staff($school, 'accounts_clerk', $school['branch_id']);
        $this->signIn($clerk);
        $response = $this->get('/s/' . $school['slug'] . '/app/learners');
        self::assertSame(303, $response->status);
        self::assertStringEndsWith('/account/password', $response->headers['Location']);
    }

    public function testPermissionChangesApplyOnTheNextRequest(): void
    {
        $school = $this->createSchool();
        $manager = $this->staff($school, 'branch_manager', $school['branch_id']);
        $this->db->run('UPDATE users SET must_change_password = 0 WHERE id = ?', [$manager]);
        $this->signIn($manager);
        $url = '/s/' . $school['slug'] . '/app/courses';
        self::assertSame(200, $this->get($url)->status);

        $roles = $this->actingAs($school['owner_id'])->get(RoleService::class);
        $codes = $this->db->all('SELECT p.id, p.code FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ?', [$school['roles']['branch_manager']]);
        $keep = array_map('strval', array_column(array_filter($codes, static fn (array $p): bool => !str_starts_with($p['code'], 'courses.')), 'id'));
        $roles->update($school['roles']['branch_manager'], ['name' => 'Branch manager', 'permissions' => $keep]);

        self::assertSame(403, $this->get($url)->status);
    }

    public function testRoleEditorRules(): void
    {
        $school = $this->createSchool();
        $owner = $this->actingAs($school['owner_id']);

        try {
            $owner->get(RoleService::class)->update($school['roles']['owner'], ['name' => 'Owner']);
            self::fail('The owner role is locked.');
        } catch (HttpException $e) {
            self::assertSame(403, $e->status);
        }

        try {
            $owner->get(StaffService::class)->assignRole($school['owner_id'], $school['roles']['viewer'], null);
            self::fail('Nobody edits their own roles.');
        } catch (HttpException $e) {
            self::assertSame(403, $e->status);
        }

        // A branch manager can't hand out more than they hold, or roles outside their branch.
        $manager = $this->staff($school, 'branch_manager', $school['branch_id']);
        $other = $owner->get(BranchService::class)->create(['name' => 'Elsewhere']);
        $clerk = $this->staff($school, 'accounts_clerk', $school['branch_id']);
        $asManager = $this->actingAs($manager)->get(StaffService::class);
        try {
            $asManager->assignRole($clerk, $school['roles']['owner'], null);
            self::fail('A branch manager cannot give the owner role.');
        } catch (HttpException) {
            $this->addToAssertionCount(1);
        }
        try {
            $asManager->assignRole($clerk, $school['roles']['viewer'], $other);
            self::fail('A branch manager cannot give roles in another branch.');
        } catch (HttpException) {
            $this->addToAssertionCount(1);
        }
        $asManager->assignRole($clerk, $school['roles']['instructor'], $school['branch_id']);
        self::assertSame(2, (int) $this->db->value('SELECT COUNT(*) FROM user_roles WHERE user_id = ? AND deleted_at IS NULL', [$clerk]));
    }

    public function testTheLastOwnerCannotBeRemoved(): void
    {
        $school = $this->createSchool();
        $second = $this->staff($school, 'owner', null);
        $assignment = (int) $this->db->value('SELECT id FROM user_roles WHERE user_id = ? AND role_id = ?', [$school['owner_id'], $school['roles']['owner']]);

        // With two owners, one can remove the other's owner role.
        $this->actingAs($second)->get(StaffService::class)->revokeRole($school['owner_id'], $assignment);
        self::assertNotNull($this->db->value('SELECT deleted_at FROM user_roles WHERE id = ?', [$assignment]));

        // Give the first user a role that can assign roles, but not settings, on all branches.
        $roleId = $this->actingAs($second)->get(RoleService::class)->create([
            'name' => 'Role admin',
            'permissions' => array_map('strval', array_column($this->db->all("SELECT id FROM permissions WHERE code IN ('staff.view', 'staff.update', 'roles.view', 'roles.assign')"), 'id')),
        ]);
        $this->actingAs($second)->get(StaffService::class)->assignRole($school['owner_id'], $roleId, null);

        // Taking the owner role from the only owner left is refused and changes nothing.
        $last = (int) $this->db->value('SELECT id FROM user_roles WHERE user_id = ? AND role_id = ? AND deleted_at IS NULL', [$second, $school['roles']['owner']]);
        try {
            $this->actingAs($school['owner_id'])->get(StaffService::class)->revokeRole($second, $last);
            self::fail('The last owner was removed.');
        } catch (ValidationException|HttpException) {
            self::assertNull($this->db->value('SELECT deleted_at FROM user_roles WHERE id = ?', [$last]));
        }
    }

    public function testStaffCannotTakeOverAccountsWithMoreAccess(): void
    {
        $school = $this->createSchool();
        $other = $this->actingAs($school['owner_id'])->get(BranchService::class)->create(['name' => 'Far branch']);
        $manager = $this->staff($school, 'branch_manager', $school['branch_id']);
        $clerk = $this->staff($school, 'accounts_clerk', $school['branch_id']);
        $farClerk = $this->staff($school, 'accounts_clerk', $other);
        $asManager = $this->actingAs($manager)->get(StaffService::class);

        // A clerk in the manager's own branch is fine.
        $asManager->resetPassword($clerk, 'Another-pass-123', 'Another-pass-123');
        $asManager->setActive($clerk, false);
        $asManager->setActive($clerk, true);

        $refused = [
            'reset the owner password' => fn () => $asManager->resetPassword($school['owner_id'], 'Taken-over-123', 'Taken-over-123'),
            'switch off the owner' => fn () => $asManager->setActive($school['owner_id'], false),
            'edit the owner' => fn () => $asManager->update($school['owner_id'], ['first_name' => 'X', 'last_name' => 'Y', 'phone' => '0799000111']),
            'reset a clerk in another branch' => fn () => $asManager->resetPassword($farClerk, 'Another-pass-123', 'Another-pass-123'),
        ];
        $hash = $this->db->value('SELECT password_hash FROM users WHERE id = ?', [$school['owner_id']]);
        foreach ($refused as $what => $attempt) {
            try {
                $attempt();
                self::fail('A branch manager could ' . $what . '.');
            } catch (HttpException $e) {
                self::assertSame(404, $e->status, $what);
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        // An all-branch helpdesk role that may reset passwords still can't reset the owner's.
        $roleId = $this->actingAs($school['owner_id'])->get(RoleService::class)->create([
            'name' => 'Helpdesk',
            'permissions' => array_map('strval', array_column($this->db->all("SELECT id FROM permissions WHERE code IN ('staff.view', 'staff.update', 'staff.deactivate', 'staff.reset_password')"), 'id')),
        ]);
        $helpdesk = $this->staff($school, 'viewer', null);
        $this->actingAs($school['owner_id'])->get(StaffService::class)->assignRole($helpdesk, $roleId, null);
        $asHelpdesk = $this->actingAs($helpdesk)->get(StaffService::class);
        foreach (['reset' => fn () => $asHelpdesk->resetPassword($school['owner_id'], 'Taken-over-123', 'Taken-over-123'), 'switch off' => fn () => $asHelpdesk->setActive($school['owner_id'], false)] as $what => $attempt) {
            try {
                $attempt();
                self::fail('Helpdesk could ' . $what . ' the owner.');
            } catch (\App\Core\ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame($hash, $this->db->value('SELECT password_hash FROM users WHERE id = ?', [$school['owner_id']]));
        self::assertSame(1, (int) $this->db->value('SELECT is_active FROM users WHERE id = ?', [$school['owner_id']]));
    }
}

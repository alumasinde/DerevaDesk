<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Seeder;
use App\Repositories\PlatformStaffRepository;
use App\Services\PlatformService;

/**
 * The platform portal pages for platform staff, platform roles, lookup lists, and adding,
 * deleting and restoring schools. Fake staff and schools only.
 */
final class PlatformPagesTest extends LessonsTestCase
{
    private function platformUser(string $role = 'platform_admin', bool $temporary = false): int
    {
        return $this->container()->get(PlatformService::class)->createStaff([
            'first_name' => 'Fake', 'last_name' => 'Staff', 'phone' => $this->uniquePhone(),
            'password' => self::PASSWORD, 'role' => $role, 'temporary' => $temporary,
        ]);
    }

    private function roleId(string $code): int
    {
        return (int) $this->db->value('SELECT id FROM roles WHERE template_code = ? AND school_id IS NULL AND deleted_at IS NULL', [$code]);
    }

    /** @param list<string> $codes */
    private function permissionIds(array $codes): array
    {
        $marks = implode(',', array_fill(0, count($codes), '?'));
        return array_map('intval', array_column($this->db->all("SELECT id FROM permissions WHERE code IN ({$marks}) AND deleted_at IS NULL", $codes), 'id'));
    }

    /** A custom platform role straight in the database, held by a new staff member. */
    private function customRoleUser(array $codes): int
    {
        $repo = $this->container()->get(PlatformStaffRepository::class);
        $roleId = $repo->createRole(['name' => 'Custom ' . random_int(1000, 999999), 'description' => null]);
        $repo->setPermissions($roleId, $this->permissionIds($codes));
        $userId = $this->platformUser('platform_support');
        $this->db->run('UPDATE user_roles SET deleted_at = NOW() WHERE user_id = ?', [$userId]);
        $repo->assign($userId, $roleId, null);
        return $userId;
    }

    private function platformAudit(string $action, string $subject): int
    {
        return (int) $this->db->value(
            'SELECT COUNT(*) FROM audit_log a JOIN audit_actions aa ON aa.id = a.audit_action_id WHERE a.school_id IS NULL AND aa.code = ? AND a.subject_type = ?',
            [$action, $subject],
        );
    }

    public function testAdminsSeeEveryNewPage(): void
    {
        $other = $this->platformUser('platform_billing');
        $this->signIn($this->platformUser());
        $lookup = (int) $this->db->value("SELECT id FROM genders WHERE code = 'female'");
        $trial = (int) $this->db->value("SELECT id FROM school_statuses WHERE code = 'trial'");
        foreach (['/platform/staff', '/platform/staff/new', '/platform/staff/' . $other, '/platform/staff/' . $other . '/edit', '/platform/staff/' . $other . '/password',
            '/platform/lookups/school-statuses/' . $trial . '/edit', '/platform/roles', '/platform/roles/new', '/platform/roles/' . $this->roleId('platform_support'),
            '/platform/lookups', '/platform/lookups/genders', '/platform/lookups/genders/' . $lookup . '/edit', '/platform/lookups/school-statuses',
            '/platform/schools/new', '/platform/schools/' . $this->school['school_id'] . '/delete', '/platform/schools?status=deleted'] as $page) {
            $this->assertStatus(200, $this->get($page), $page);
        }
        $this->assertStatus(404, $this->get('/platform/lookups/no-such-list'));
    }

    public function testSupportAndBillingCannotManageStaffRolesOrLookups(): void
    {
        foreach (['platform_support', 'platform_billing'] as $role) {
            $this->signIn($this->platformUser($role));
            foreach (['/platform/staff', '/platform/staff/new', '/platform/roles', '/platform/lookups', '/platform/schools/new', '/platform/schools/' . $this->school['school_id'] . '/delete'] as $page) {
                $this->assertStatus(403, $this->get($page), $role . ' ' . $page);
            }
            $this->assertStatus(403, $this->request('POST', '/platform/schools/' . $this->school['school_id'] . '/delete', ['confirm_name' => 'Test School', 'delete_reason' => 'x']));
        }
        self::assertNull($this->db->value('SELECT deleted_at FROM schools WHERE id = ?', [$this->school['school_id']]));
    }

    public function testAdminAddsStaffWhoMustChangeTheirPassword(): void
    {
        $this->signIn($this->platformUser());
        $phone = $this->uniquePhone();
        $bad = $this->request('POST', '/platform/staff', ['first_name' => 'New', 'last_name' => 'Helper', 'phone' => $phone, 'role_id' => $this->roleId('platform_support'), 'password' => 'short', 'password_confirmation' => 'short']);
        $this->assertStatus(422, $bad);

        $response = $this->request('POST', '/platform/staff', [
            'first_name' => 'New', 'middle_name' => 'Fake', 'last_name' => 'Helper', 'phone' => $phone, 'email' => 'new.helper@example.test',
            'role_id' => $this->roleId('platform_support'), 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ]);
        $this->assertStatus(303, $response);
        $row = $this->db->one("SELECT * FROM users WHERE email = 'new.helper@example.test'") ?? self::fail('not created');
        self::assertNull($row['school_id']);
        self::assertSame(1, (int) $row['must_change_password']);
        self::assertSame('Fake', $row['middle_name']);
        $this->assertStatus(200, $this->get('/platform/staff/' . $row['id']));
        self::assertSame(1, $this->platformAudit('create', 'platform_user'));
        self::assertSame(1, $this->platformAudit('role_assign', 'platform_user'));

        // They are sent to change the password, then reach only support pages.
        $this->signIn((int) $row['id']);
        self::assertSame('/platform/account/password', $this->get('/platform/schools')->headers['Location']);
    }

    public function testStaffCannotChangeThemselvesAndAdminsCanSwitchOthersOff(): void
    {
        $admin = $this->platformUser();
        $other = $this->platformUser('platform_support');
        $this->signIn($admin);
        $this->assertStatus(403, $this->request('POST', '/platform/staff/' . $admin . '/active', ['active' => '0']));
        $this->assertStatus(403, $this->request('POST', '/platform/staff/' . $admin . '/roles', ['role_id' => $this->roleId('platform_billing')]));
        $this->assertStatus(403, $this->request('POST', '/platform/staff/' . $admin . '/password', ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD]));

        $this->assertStatus(303, $this->request('POST', '/platform/staff/' . $other . '/roles', ['role_id' => $this->roleId('platform_billing')]));
        $assignment = (int) $this->db->value('SELECT ur.id FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.template_code = ? AND ur.deleted_at IS NULL', [$other, 'platform_billing']);
        $this->assertStatus(303, $this->request('POST', '/platform/staff/' . $other . '/roles/' . $assignment . '/revoke'));
        $this->assertStatus(303, $this->request('POST', '/platform/staff/' . $other . '/password', ['password' => 'another fake password', 'password_confirmation' => 'another fake password']));
        self::assertSame(1, (int) $this->db->value('SELECT must_change_password FROM users WHERE id = ?', [$other]));
        $this->assertStatus(303, $this->request('POST', '/platform/staff/' . $other . '/active', ['active' => '0']));
        self::assertSame(0, (int) $this->db->value('SELECT is_active FROM users WHERE id = ?', [$other]));

        // Switched off, they can no longer use the portal.
        $this->signIn($other);
        self::assertNotSame(200, $this->get('/platform/schools')->status);
    }

    public function testNobodyCanGiveAwayPermissionsTheyDoNotHold(): void
    {
        $manager = $this->customRoleUser(['platform.staff.view', 'platform.staff.assign_roles', 'platform.schools.view']);
        $target = $this->platformUser('platform_support');
        $this->signIn($manager);
        // Refused: back to their page with the reason.
        $response = $this->request('POST', '/platform/staff/' . $target . '/roles', ['role_id' => $this->roleId('platform_admin')]);
        $this->assertStatus(303, $response);
        self::assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM user_roles WHERE user_id = ? AND role_id = ? AND deleted_at IS NULL', [$target, $this->roleId('platform_admin')]));
    }

    public function testTheLastPersonWhoCanManageAccessCannotBeSwitchedOff(): void
    {
        $admin = $this->platformUser();
        $this->db->run(
            'UPDATE user_roles ur JOIN users u ON u.id = ur.user_id SET ur.deleted_at = NOW() WHERE u.school_id IS NULL AND u.id <> ?',
            [$admin],
        );
        $switcher = $this->customRoleUser(['platform.staff.view', 'platform.staff.deactivate']);
        $this->signIn($switcher);
        // The switch is refused and they go back to the page with the reason.
        $this->assertStatus(303, $this->request('POST', '/platform/staff/' . $admin . '/active', ['active' => '0']));
        self::assertSame(1, (int) $this->db->value('SELECT is_active FROM users WHERE id = ?', [$admin]));
    }

    public function testRolesCanBeMadeEditedAndDeletedButNotTheLockedOneOrYourOwn(): void
    {
        $admin = $this->platformUser();
        $this->signIn($admin);
        $perms = $this->permissionIds(['platform.schools.view', 'platform.support.view']);
        $this->assertStatus(303, $this->request('POST', '/platform/roles', ['name' => 'Fake helpdesk', 'description' => 'Fake role', 'permissions' => array_map('strval', $perms)]));
        $id = (int) $this->db->value("SELECT id FROM roles WHERE name = 'Fake helpdesk' AND school_id IS NULL");
        self::assertSame(1, (int) $this->db->value('SELECT is_platform FROM roles WHERE id = ?', [$id]));
        self::assertSame(2, (int) $this->db->value('SELECT COUNT(*) FROM role_permissions WHERE role_id = ?', [$id]));

        $this->assertStatus(303, $this->request('POST', '/platform/roles/' . $id, ['name' => 'Fake helpdesk', 'permissions' => [(string) $perms[0]]]));
        self::assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM role_permissions WHERE role_id = ?', [$id]));
        self::assertSame(1, $this->platformAudit('permission_change', 'platform_role'));

        // School permissions can't be slipped into a platform role.
        $schoolPerm = (int) $this->db->value("SELECT id FROM permissions WHERE code = 'learners.view'");
        $this->request('POST', '/platform/roles/' . $id, ['name' => 'Fake helpdesk', 'permissions' => [(string) $perms[0], (string) $schoolPerm]]);
        self::assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM role_permissions WHERE role_id = ? AND permission_id = ?', [$id, $schoolPerm]));

        $this->assertStatus(403, $this->request('POST', '/platform/roles/' . $this->roleId('platform_admin'), ['name' => 'Renamed']));
        $this->assertStatus(403, $this->request('POST', '/platform/roles/' . $this->roleId('platform_admin') . '/delete'));

        $this->assertStatus(303, $this->request('POST', '/platform/roles/' . $id . '/delete'));
        self::assertNotNull($this->db->value('SELECT deleted_at FROM roles WHERE id = ?', [$id]));

        // Someone holding an editable role can't edit it.
        $holder = $this->customRoleUser(['platform.roles.view', 'platform.roles.update', 'platform.schools.view']);
        $held = (int) $this->db->value('SELECT role_id FROM user_roles WHERE user_id = ? AND deleted_at IS NULL', [$holder]);
        $this->signIn($holder);
        $this->assertStatus(403, $this->request('POST', '/platform/roles/' . $held, ['name' => 'Bigger', 'permissions' => []]));
    }

    public function testReseedingKeepsEditedPlatformRoles(): void
    {
        $this->signIn($this->platformUser());
        $support = $this->roleId('platform_support');
        $keep = $this->permissionIds(['platform.schools.view']);
        $this->assertStatus(303, $this->request('POST', '/platform/roles/' . $support, ['name' => 'Support', 'permissions' => array_map('strval', $keep)]));
        (new Seeder($this->db, self::basePath() . '/database/seeds'))->run();
        self::assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM role_permissions WHERE role_id = ?', [$support]));
        $admin = $this->roleId('platform_admin');
        $all = (int) $this->db->value('SELECT COUNT(*) FROM permissions WHERE is_platform = 1 AND deleted_at IS NULL');
        self::assertSame($all, (int) $this->db->value('SELECT COUNT(*) FROM role_permissions WHERE role_id = ?', [$admin]));
    }

    public function testLookupValuesCanBeAddedRenamedAndSwitchedOffOnOpenListsOnly(): void
    {
        $this->signIn($this->platformUser());
        $this->assertStatus(303, $this->request('POST', '/platform/lookups/id-document-types', ['code' => 'fake_card', 'name' => 'Fake card']));
        $id = (int) $this->db->value("SELECT id FROM id_document_types WHERE code = 'fake_card'");
        self::assertGreaterThan(0, $id);
        $this->assertStatus(422, $this->request('POST', '/platform/lookups/id-document-types', ['code' => 'fake_card', 'name' => 'Again']));
        $this->assertStatus(422, $this->request('POST', '/platform/lookups/id-document-types', ['code' => 'bad code!', 'name' => 'Bad']));
        $this->assertStatus(403, $this->request('POST', '/platform/lookups/school-statuses', ['code' => 'fake', 'name' => 'Fake']));

        $this->assertStatus(303, $this->request('POST', '/platform/lookups/id-document-types/' . $id, ['name' => 'Fake card (renamed)', 'sort_order' => '5', 'is_active' => '0']));
        $row = $this->db->one('SELECT * FROM id_document_types WHERE id = ?', [$id]) ?? self::fail('gone');
        self::assertSame('Fake card (renamed)', $row['name']);
        self::assertSame(0, (int) $row['is_active']);
        self::assertSame(2, $this->platformAudit('create', 'lookup') + $this->platformAudit('update', 'lookup'));

        // A fixed list can be renamed but never switched off.
        $trial = (int) $this->db->value("SELECT id FROM school_statuses WHERE code = 'trial'");
        $this->assertStatus(303, $this->request('POST', '/platform/lookups/school-statuses/' . $trial, ['name' => 'Free trial', 'sort_order' => '10', 'is_active' => '0']));
        self::assertSame(1, (int) $this->db->value('SELECT is_active FROM school_statuses WHERE id = ?', [$trial]));

        // Every gender but one switched off: the last one stays on.
        $genders = $this->db->all('SELECT id, name, sort_order FROM genders WHERE is_active = 1 AND deleted_at IS NULL ORDER BY id');
        $last = array_pop($genders);
        foreach ($genders as $g) {
            $this->assertStatus(303, $this->request('POST', '/platform/lookups/genders/' . $g['id'], ['name' => $g['name'], 'sort_order' => (string) $g['sort_order'], 'is_active' => '0']));
        }
        $this->assertStatus(422, $this->request('POST', '/platform/lookups/genders/' . $last['id'], ['name' => $last['name'], 'sort_order' => (string) $last['sort_order'], 'is_active' => '0']));
    }

    public function testAdminAddsASchoolOnATrialWithATemporaryOwnerPassword(): void
    {
        $this->signIn($this->platformUser());
        $base = [
            'name' => 'Fake Platform Driving School', 'plan' => 'starter', 'branch' => 'Town branch', 'town' => 'Nakuru',
            'owner_first_name' => 'Fake', 'owner_last_name' => 'Owner', 'owner_phone' => $this->uniquePhone(),
            'owner_password' => self::PASSWORD, 'owner_password_confirmation' => self::PASSWORD,
        ];
        $this->assertStatus(422, $this->request('POST', '/platform/schools', ['plan' => 'nope'] + $base));
        $response = $this->request('POST', '/platform/schools', $base);
        $this->assertStatus(303, $response);
        $school = $this->db->one("SELECT s.*, ss.code AS status_code FROM schools s JOIN school_statuses ss ON ss.id = s.school_status_id WHERE s.slug = 'fake-platform-driving-school'") ?? self::fail('no school');
        self::assertSame('trial', $school['status_code']);
        $owner = $this->db->one('SELECT * FROM users WHERE school_id = ?', [$school['id']]) ?? self::fail('no owner');
        self::assertSame(1, (int) $owner['must_change_password']);
        self::assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM branches WHERE school_id = ? AND name = 'Town branch'", [$school['id']]));

        // The same name again needs its own web address.
        $again = $this->request('POST', '/platform/schools', ['owner_phone' => $this->uniquePhone()] + $base);
        $this->assertStatus(422, $again);
    }

    public function testDeletingASchoolNeedsItsNameStopsItAndCanBeUndone(): void
    {
        $id = (int) $this->school['school_id'];
        $name = (string) $this->db->value('SELECT name FROM schools WHERE id = ?', [$id]);
        $slug = (string) $this->db->value('SELECT slug FROM schools WHERE id = ?', [$id]);
        $admin = $this->platformUser();
        $this->signIn($admin);

        $this->assertStatus(422, $this->request('POST', '/platform/schools/' . $id . '/delete', ['confirm_name' => 'Wrong name', 'delete_reason' => 'Fake test']));
        $this->assertStatus(422, $this->request('POST', '/platform/schools/' . $id . '/delete', ['confirm_name' => $name, 'delete_reason' => '']));
        self::assertNull($this->db->value('SELECT deleted_at FROM schools WHERE id = ?', [$id]));

        $this->assertStatus(303, $this->request('POST', '/platform/schools/' . $id . '/delete', ['confirm_name' => strtoupper($name), 'delete_reason' => 'Fake test closure']));
        $row = $this->db->one('SELECT * FROM schools WHERE id = ?', [$id]) ?? self::fail('row erased');
        self::assertNotNull($row['deleted_at']);
        self::assertSame($admin, (int) $row['deleted_by_user_id']);
        self::assertSame('Fake test closure', $row['delete_reason']);
        self::assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM audit_log a JOIN audit_actions aa ON aa.id = a.audit_action_id WHERE a.school_id IS NULL AND aa.code = 'delete' AND a.subject_type = 'school'"));
        $this->assertStatus(404, $this->get('/platform/schools/' . $id));
        self::assertStringContainsString('Fake test closure', $this->get('/platform/schools?status=deleted')->body);

        // Its people can't get in and its pages are gone.
        $this->signIn($this->school['owner_id']);
        self::assertNotSame(200, $this->get('/s/' . $slug)->status);

        $this->signIn($admin);
        $this->assertStatus(303, $this->request('POST', '/platform/schools/' . $id . '/restore'));
        $back = $this->db->one('SELECT s.*, ss.code AS status_code FROM schools s JOIN school_statuses ss ON ss.id = s.school_status_id WHERE s.id = ?', [$id]) ?? self::fail('gone');
        self::assertNull($back['deleted_at']);
        self::assertSame('suspended', $back['status_code']);
        self::assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM audit_log a JOIN audit_actions aa ON aa.id = a.audit_action_id WHERE a.school_id IS NULL AND aa.code = 'restore' AND a.subject_type = 'school'"));
        $this->assertStatus(404, $this->request('POST', '/platform/schools/' . $id . '/restore'));
    }
}

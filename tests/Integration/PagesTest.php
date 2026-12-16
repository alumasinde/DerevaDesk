<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Repositories\LookupRepository;

/** Drives the pages over HTTP the way a browser or HTMX would. */
final class PagesTest extends IntegrationTestCase
{
    private string $base;

    /** @var array{school_id: int, branch_id: int, owner_id: int, slug: string, roles: array<string, int>} */
    private array $school;

    protected function setUp(): void
    {
        parent::setUp();
        $this->school = $this->createSchool();
        $this->base = '/s/' . $this->school['slug'] . '/app';
        $this->signIn($this->school['owner_id']);
    }

    private function lookup(string $table, string $code): string
    {
        return (string) $this->container()->get(LookupRepository::class)->idFor($table, $code);
    }

    private function newId(string $table): int
    {
        return (int) $this->db->value("SELECT MAX(id) FROM {$table} WHERE school_id = ?", [$this->school['school_id']]);
    }

    public function testAFullDayAtTheFrontDesk(): void
    {
        // Branch
        $this->assertStatus(303, $this->request('POST', $this->base . '/branches', ['name' => 'Second branch', 'town' => 'Sample Town', 'phone' => '0700 111 222']), 'branch');
        $branchId = $this->newId('branches');

        // Course, with a bad price first
        $bad = $this->request('POST', $this->base . '/courses', ['name' => 'Car', 'licence_class_id' => $this->lookup('licence_classes', 'B2'), 'price' => 'lots']);
        $this->assertStatus(422, $bad, 'bad course');
        self::assertStringContainsString('value="Car"', $bad->body, 'The form keeps what was typed.');
        $this->assertStatus(303, $this->request('POST', $this->base . '/courses', ['name' => 'Car', 'licence_class_id' => $this->lookup('licence_classes', 'B2'), 'lessons' => '30', 'price' => '15000']), 'course');
        $courseId = $this->newId('courses');

        // Learner
        $this->assertStatus(303, $this->request('POST', $this->base . '/learners', [
            'branch_id' => (string) $branchId, 'first_name' => 'Sample', 'middle_name' => 'Middle', 'last_name' => 'Person',
            'phone' => '0700 333 444', 'gender_id' => $this->lookup('genders', 'female'),
            'id_document_type_id' => $this->lookup('id_document_types', 'national_id'), 'id_number' => '12345678',
        ]), 'learner');
        $learnerId = $this->newId('learners');
        $show = $this->get($this->base . '/learners/' . $learnerId);
        $this->assertStatus(200, $show);
        self::assertStringContainsString('Sample Middle Person', $show->body);

        // Enrol and pay
        $this->assertStatus(303, $this->request('POST', $this->base . '/learners/' . $learnerId . '/enrol', [
            'course_id' => (string) $courseId, 'starts_on' => '2026-12-01', 'payment_plan_type_id' => $this->lookup('payment_plan_types', 'pay_as_you_go'),
        ]), 'enrol');
        $enrolmentId = $this->newId('enrolments');
        $this->assertStatus(200, $this->get($this->base . '/enrolments/' . $enrolmentId . '/pay'));
        $this->assertStatus(303, $this->request('POST', $this->base . '/enrolments/' . $enrolmentId . '/pay', [
            'amount' => '4000', 'payment_method_id' => $this->lookup('payment_methods', 'cash'),
        ]), 'payment');
        $paymentId = $this->newId('payments');
        $receipt = $this->get($this->base . '/payments/' . $paymentId);
        $this->assertStatus(200, $receipt);
        self::assertStringContainsString('RCT-000001', $receipt->body);
        self::assertStringContainsString('KES 4,000', $receipt->body);

        // HTMX search returns just the results
        $partial = $this->get($this->base . '/learners?q=Sample', ['hx-request' => 'true', 'hx-target' => 'results']);
        $this->assertStatus(200, $partial);
        self::assertStringNotContainsString('<html', $partial->body);
        self::assertStringContainsString('Sample', $partial->body);
        $learnerNo = (string) $this->db->value('SELECT learner_no FROM learners WHERE id = ?', [$learnerId]);
        $byPhone = $this->get($this->base . '/learners?q=' . rawurlencode('0700 333'), ['hx-request' => 'true', 'hx-target' => 'results']);
        self::assertStringContainsString($learnerNo, $byPhone->body, 'A phone typed as 07... finds the learner.');

        // HTMX form posts redirect with HX-Location
        $htmx = $this->request('POST', $this->base . '/payments/' . $paymentId . '/reverse', ['reason' => 'Typed the wrong amount'], ['hx-request' => 'true']);
        $this->assertStatus(200, $htmx, 'reverse');
        self::assertArrayHasKey('HX-Location', $htmx->headers);
        self::assertSame('15000.00', $this->db->value('SELECT balance FROM enrolments WHERE id = ?', [$enrolmentId]));

        // Every page renders with data in it
        $staffId = $this->school['owner_id'];
        $roleId = $this->school['roles']['branch_manager'];
        foreach ([
            '', '/branches', '/branches/new', '/branches/' . $branchId . '/edit',
            '/staff', '/staff/new', '/staff/' . $staffId, '/staff/' . $staffId . '/edit',
            '/roles', '/roles/new', '/roles/' . $roleId,
            '/courses', '/courses/new', '/courses/' . $courseId . '/edit', '/courses?deleted=1',
            '/learners', '/learners/new', '/learners/' . $learnerId . '/edit', '/learners/' . $learnerId . '/enrol', '/learners?balance=owing&sort=name&dir=desc',
            '/enrolments/' . $enrolmentId . '/edit', '/payments', '/payments?method=' . $this->lookup('payment_methods', 'cash') . '&from=2026-01-01',
            '/settings', '/audit', '/account/password',
            '/mpesa', '/mpesa?view=all', '/settings/mpesa', '/settings/sms', '/sms', '/enrolments/' . $enrolmentId . '/stk',
        ] as $path) {
            $this->assertStatus(200, $this->get($this->base . $path), $path);
        }
    }

    public function testStaffRolesAndSettingsForms(): void
    {
        $this->assertStatus(303, $this->request('POST', $this->base . '/staff', [
            'first_name' => 'New', 'last_name' => 'Clerk', 'phone' => '0700 555 666', 'email' => 'clerk@example.test',
            'branch_id' => (string) $this->school['branch_id'], 'role_id' => (string) $this->school['roles']['accounts_clerk'],
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ]), 'staff');
        $staffId = (int) $this->db->value('SELECT MAX(id) FROM users WHERE school_id = ?', [$this->school['school_id']]);
        $this->assertStatus(200, $this->get($this->base . '/staff/' . $staffId));
        $this->assertStatus(303, $this->request('POST', $this->base . '/staff/' . $staffId . '/roles', [
            'role_id' => (string) $this->school['roles']['viewer'], 'branch_id' => 'all',
        ]), 'assign');

        $permissionIds = array_map('strval', array_column($this->db->all("SELECT id FROM permissions WHERE code IN ('learners.view', 'payments.view')"), 'id'));
        $this->assertStatus(303, $this->request('POST', $this->base . '/roles', ['name' => 'Front desk', 'permissions' => $permissionIds]), 'role');
        $duplicateName = $this->request('POST', $this->base . '/roles', ['name' => 'Front desk']);
        $this->assertStatus(422, $duplicateName);

        $this->assertStatus(303, $this->request('POST', $this->base . '/settings', [
            'name' => 'Renamed School', 'phone' => '0700 777 888', 'learner_no_prefix' => 'RS', 'receipt_footer' => 'Thank you.',
        ]), 'settings');
        self::assertSame('Renamed School', $this->db->value('SELECT name FROM schools WHERE id = ?', [$this->school['school_id']]));

        $this->assertStatus(303, $this->request('POST', $this->base . '/account/password', [
            'current_password' => self::PASSWORD, 'password' => 'a-brand-new-password', 'password_confirmation' => 'a-brand-new-password',
        ]), 'password');
    }

    public function testEveryPageCarriesSecurityHeadersAndNoInlineScript(): void
    {
        $page = $this->get($this->base);
        $this->assertStatus(200, $page);
        $csp = $page->headers['Content-Security-Policy'] ?? '';
        self::assertStringContainsString("script-src 'self'", $csp);
        self::assertStringContainsString("frame-ancestors 'none'", $csp);
        self::assertSame('nosniff', $page->headers['X-Content-Type-Options'] ?? null);
        self::assertSame('no-store, private', $page->headers['Cache-Control'] ?? null);
        self::assertArrayNotHasKey('Strict-Transport-Security', $page->headers, 'HSTS only in production over https.');

        // A strict script-src blocks inline handlers and inline scripts, so the templates have none.
        $views = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::basePath() . '/resources/views', \FilesystemIterator::SKIP_DOTS));
        foreach ($views as $file) {
            $source = (string) file_get_contents((string) $file);
            self::assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=|<script(?![^>]*\bsrc=)|javascript:/i', $source, (string) $file);
        }
    }
}

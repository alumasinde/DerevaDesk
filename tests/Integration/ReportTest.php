<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\BranchService;
use App\Services\PaymentService;
use App\Services\ReportService;
use App\Support\LocalTime;

/** Owner and branch manager dashboards, the three reports and the CSV exports. */
final class ReportTest extends LessonsTestCase
{
    private const DAY = '2027-03-01';

    private function today(): string
    {
        return $this->container()->get(LocalTime::class)->today();
    }

    /** Records a payment now, as the owner. */
    private function pay(int $enrolmentId, string $amount, string $method = 'cash', string $reference = ''): int
    {
        return $this->actingAs($this->school['owner_id'])->get(PaymentService::class)->record($enrolmentId, [
            'amount' => $amount, 'payment_method_id' => (string) $this->lookup('payment_methods', $method), 'reference' => $reference,
        ]);
    }

    private function auditExports(string $what): array
    {
        return $this->db->all(
            "SELECT a.details FROM audit_log a JOIN audit_actions aa ON aa.id = a.audit_action_id
              WHERE aa.code = 'export' AND a.school_id = ? AND a.subject_type = ? ORDER BY a.id",
            [$this->school['school_id'], $what],
        );
    }

    public function testCollectedCountsPaymentsLessRefundsAndLeavesOutReversals(): void
    {
        $e = $this->enrolment('B2', 'Ann');
        $cash = $this->pay($e, '5000');
        $this->pay($e, '3000', 'bank', 'BANK-1');
        $reversed = $this->pay($e, '1000');
        $c = $this->actingAs($this->school['owner_id']);
        $payments = $c->get(PaymentService::class);
        $payments->reverse($reversed, 'Typed twice');
        $payments->refund($cash, ['amount' => '500', 'refund_method_id' => (string) $this->lookup('refund_methods', 'cash'), 'reason' => 'Overpaid']);

        $reports = $c->get(ReportService::class);
        $today = $this->today();
        self::assertSame('7500.00', $reports->collected(null, $today, $today));
        $day = $reports->dailyCash(null, $today);
        self::assertSame('8000.00', $day['total_in']);
        self::assertSame('500.00', $day['total_out']);
        self::assertSame('7500.00', $day['net']);
        self::assertCount(2, $day['payments'], 'the reversed payment is left out');
        self::assertSame(['Cash' => '5000.00', 'Bank' => '3000.00'], array_intersect_key($day['by_method'], ['Cash' => 1, 'Bank' => 1]));
        self::assertSame('0.00', $reports->dailyCash(null, LocalTime::addDays($today, -1))['total_in']);

        $this->signIn($this->school['owner_id']);
        $page = $this->get($this->base . '/reports/cash');
        $this->assertStatus(200, $page);
        self::assertStringContainsString('Money in', $page->body);
        $this->assertStatus(200, $this->get($this->base . '/reports'));
        $fragment = $this->get($this->base . '/reports/cash?date=' . $today, ['hx-request' => 'true', 'hx-target' => 'report']);
        $this->assertStatus(200, $fragment);
        self::assertStringNotContainsString('<html', $fragment->body, 'the filter swaps only the report');
        self::assertStringContainsString('Money in', $fragment->body);
        $blocks = $this->get($this->base . '?branch=' . $this->school['branch_id'], ['hx-request' => 'true', 'hx-target' => 'blocks']);
        self::assertStringNotContainsString('<html', $blocks->body);
        self::assertStringContainsString('/dashboard/top', $blocks->body);

        foreach (['top', 'needs-action', 'today', 'trends'] as $block) {
            $this->assertStatus(200, $this->get($this->base . '/dashboard/' . $block), $block);
        }
        $top = $this->get($this->base . '/dashboard/top');
        self::assertStringContainsString('7,500', $top->body, 'collected today on the dashboard matches the report');
        $this->assertStatus(404, $this->get($this->base . '/dashboard/nonsense'));
        $this->assertStatus(404, $this->get($this->base . '/dashboard/branches'), 'one branch has no branch table');
    }

    public function testBalancesShowTheOverduePartOnly(): void
    {
        $late = $this->enrolment('B2', 'Late');
        $this->enrolment('B2', 'Flexible');
        // A full-fee plan that started in January is due in full.
        $this->db->run(
            'UPDATE payment_plans SET payment_plan_type_id = ? WHERE enrolment_id = ?',
            [$this->lookup('payment_plan_types', 'full'), $late],
        );
        $this->pay($late, '4000');

        $reports = $this->actingAs($this->school['owner_id'])->get(ReportService::class);
        $all = $reports->owing(null);
        self::assertCount(2, $all);
        $overdue = $reports->owing(null, true);
        self::assertCount(1, $overdue, 'pay as you go is never overdue');
        self::assertSame('16000.00', $overdue[0]['overdue']);
        self::assertSame(['count' => 1, 'total' => '16000.00'], $reports->overdueSummary(null));

        $this->signIn($this->school['owner_id']);
        $page = $this->get($this->base . '/reports/balances?overdue=1');
        $this->assertStatus(200, $page);
        self::assertStringContainsString('Late', $page->body);
        self::assertStringNotContainsString('Flexible', $page->body);

        $csv = $this->get($this->base . '/reports/balances?format=csv');
        $this->assertStatus(200, $csv);
        self::assertStringStartsWith("\xEF\xBB\xBF", $csv->body);
        self::assertStringContainsString('text/csv', $csv->headers['Content-Type']);
        self::assertStringContainsString('attachment;', $csv->headers['Content-Disposition']);
        self::assertStringContainsString('Phone', $csv->body);
        self::assertCount(3, array_filter(explode("\r\n", $csv->body)), 'header and two learners');
        self::assertSame(2, json_decode((string) $this->auditExports('report_balances')[0]['details'], true)['rows']);
    }

    public function testLessonsPerInstructorCountsEachStatus(): void
    {
        $peter = $this->instructor('Peter');
        $this->instructor('Mary');
        $car = $this->vehicle('KDA 100A');
        $ann = $this->enrolment('B2', 'Ann');
        $this->signIn($this->school['owner_id']);
        foreach (['08:00', '10:00', '12:00', '14:00'] as $time) {
            $this->assertStatus(303, $this->request('POST', $this->base . '/lessons', [
                'enrolment_id' => (string) $ann, 'lesson_type_id' => (string) $this->lookup('lesson_types', 'practical'),
                'instructor_id' => (string) $peter['instructor_id'], 'vehicle_id' => (string) $car,
                'date' => self::DAY, 'start_time' => $time, 'minutes' => '90',
            ]));
        }
        $ids = array_map('intval', array_column($this->db->all('SELECT id FROM lessons WHERE school_id = ? ORDER BY starts_at', [$this->school['school_id']]), 'id'));
        foreach (['done', 'done', 'missed', 'cancelled'] as $i => $status) {
            $this->db->run('UPDATE lessons SET lesson_status_id = ? WHERE id = ?', [$this->lookup('lesson_statuses', $status), $ids[$i]]);
        }

        $rows = $this->actingAs($this->school['owner_id'])->get(ReportService::class)->lessonsPerInstructor(null, self::DAY, self::DAY);
        self::assertCount(1, $rows, 'only instructors with lessons in the dates');
        self::assertSame([0, 2, 1, 1, 3.0], [(int) $rows[0]['booked'], (int) $rows[0]['done'], (int) $rows[0]['missed'], (int) $rows[0]['cancelled'], $rows[0]['hours_done']]);

        $page = $this->get($this->base . '/reports/lessons?from=' . self::DAY . '&to=' . self::DAY);
        $this->assertStatus(200, $page);
        self::assertStringContainsString('Peter', $page->body);
        $csv = $this->get($this->base . '/reports/lessons?from=' . self::DAY . '&to=' . self::DAY . '&format=csv');
        $this->assertStatus(200, $csv);
        self::assertStringContainsString('Booked,Done,Missed,Cancelled', $csv->body);
        self::assertStringContainsString(',0,2,1,1,3', $csv->body);
        $this->assertStatus(200, $this->get($this->base . '/reports/lessons?from=bad&to=2027-99-99'), 'bad dates fall back to the defaults');
    }

    public function testCsvExportsEscapeFormulasAndFollowPermissions(): void
    {
        $e = $this->enrolment('B2', 'Ann');
        $this->pay($e, '2500', 'bank', '=SUM(A1:A9)');
        $this->db->run("UPDATE learners SET id_number = '12345678' WHERE id = (SELECT learner_id FROM enrolments WHERE id = ?)", [$e]);

        $this->signIn($this->school['owner_id']);
        $payments = $this->get($this->base . '/payments/export');
        $this->assertStatus(200, $payments);
        self::assertStringContainsString("'=SUM(A1:A9)", $payments->body);
        self::assertStringNotContainsString(',=SUM', $payments->body);
        self::assertStringContainsString('2500.00', $payments->body);

        $learners = $this->get($this->base . '/learners/export');
        $this->assertStatus(200, $learners);
        self::assertStringContainsString('ID number', $learners->body);
        self::assertStringContainsString('12345678', $learners->body);
        self::assertSame(1, json_decode((string) $this->auditExports('learners')[0]['details'], true)['rows']);

        // An accounts clerk exports payments, but not learners or reports.
        $clerk = $this->staff('accounts_clerk', $this->school['branch_id'], 'Clerk');
        $this->signIn($clerk);
        $this->assertStatus(200, $this->get($this->base . '/payments/export'));
        $this->assertStatus(403, $this->get($this->base . '/learners/export'));
        $this->assertStatus(200, $this->get($this->base . '/reports/cash'));
        $this->assertStatus(403, $this->get($this->base . '/reports/cash?format=csv'));
        $this->assertStatus(403, $this->get($this->base . '/reports/lessons'));

        // Without learners.view_id_number the ID column is left out.
        $role = $this->school['roles']['branch_manager'];
        $this->db->run(
            "DELETE FROM role_permissions WHERE role_id = ? AND permission_id = (SELECT id FROM permissions WHERE code = 'learners.view_id_number')",
            [$role],
        );
        $manager = $this->staff('branch_manager', $this->school['branch_id'], 'Mary');
        $this->signIn($manager);
        $learners = $this->get($this->base . '/learners/export');
        $this->assertStatus(200, $learners);
        self::assertStringNotContainsString('ID number', $learners->body);
        self::assertStringNotContainsString('12345678', $learners->body);
        self::assertStringContainsString('Phone', $learners->body);
    }

    public function testABranchManagerOnlySeesTheirOwnBranch(): void
    {
        $far = $this->actingAs($this->school['owner_id'])->get(BranchService::class)->create(['name' => 'Far branch']);
        $here = $this->enrolment('B2', 'Near');
        $there = $this->enrolment('B2', 'Faraway', $far);
        $this->pay($here, '1000');
        $this->pay($there, '9000');
        $manager = $this->staff('branch_manager', $this->school['branch_id'], 'Mary');
        // The branch table is the owner dashboard of the Multi-branch plan.
        $this->db->run("UPDATE schools SET plan_id = (SELECT id FROM plans WHERE code = 'multi_branch') WHERE id = ?", [$this->school['school_id']]);

        $this->signIn($this->school['owner_id']);
        $shell = $this->get($this->base);
        $this->assertStatus(200, $shell);
        self::assertStringContainsString('/dashboard/branches', $shell->body, 'the owner with two branches gets the branch table');
        $table = $this->get($this->base . '/dashboard/branches');
        $this->assertStatus(200, $table);
        self::assertStringContainsString('Far branch', $table->body);
        self::assertStringContainsString('10,000', $this->get($this->base . '/dashboard/top')->body);
        self::assertStringContainsString('9,000', $this->get($this->base . '/dashboard/top?branch=' . $far)->body);

        $this->signIn($manager);
        $shell = $this->get($this->base);
        $this->assertStatus(200, $shell);
        self::assertStringNotContainsString('/dashboard/branches', $shell->body);
        $this->assertStatus(404, $this->get($this->base . '/dashboard/branches'));
        $top = $this->get($this->base . '/dashboard/top?branch=' . $far);
        self::assertStringContainsString('1,000', $top->body, 'a branch outside their scope is ignored');
        self::assertStringNotContainsString('KES 10,000', $top->body);
        self::assertStringNotContainsString('KES 9,000', $top->body);

        $cash = $this->get($this->base . '/reports/cash?format=csv&branch=' . $far);
        $this->assertStatus(200, $cash);
        self::assertStringNotContainsString('Faraway', $cash->body);
        self::assertStringContainsString('Near', $cash->body);
        $learners = $this->get($this->base . '/learners/export');
        self::assertStringNotContainsString('Faraway', $learners->body);
        $payments = $this->get($this->base . '/payments/export');
        self::assertStringNotContainsString('Faraway', $payments->body);
        self::assertStringNotContainsString('Faraway', $this->get($this->base . '/reports/balances')->body);

        // Instructors have no dashboard blocks, and other schools can't see these pages.
        $teacher = $this->instructor('Ted');
        $this->signIn($teacher['user_id']);
        $this->assertStatus(303, $this->get($this->base));
        self::assertContains($this->get($this->base . '/dashboard/top')->status, [403, 404]);
        self::assertContains($this->get($this->base . '/reports')->status, [403, 404]);

        $other = $this->createSchool('Other School');
        $this->signIn($other['owner_id']);
        $this->assertStatus(404, $this->get($this->base . '/reports/cash'));
        $this->assertStatus(404, $this->get($this->base . '/payments/export'));
    }
}

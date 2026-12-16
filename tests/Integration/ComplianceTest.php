<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\BranchService;
use App\Services\ComplianceService;
use App\Services\SmsService;
use App\Services\VehicleService;
use App\Support\LocalTime;

/** Expiry alerts, the instructors-per-branch check, the Compliance page and the plan's car limit. */
final class ComplianceTest extends LessonsTestCase
{
    private function day(int $offset): string
    {
        return LocalTime::addDays($this->container()->get(LocalTime::class)->today(), $offset);
    }

    private function sync(bool $notify = true): array
    {
        return $this->actingAs($this->school['owner_id'])->get(ComplianceService::class)->sync($notify);
    }

    /** @return list<array<string, mixed>> */
    private function alerts(string $type, bool $openOnly = true): array
    {
        return $this->db->all(
            'SELECT a.* FROM alerts a JOIN alert_types t ON t.id = a.alert_type_id WHERE a.school_id = ? AND t.code = ?' . ($openOnly ? ' AND a.resolved_at IS NULL' : '') . ' ORDER BY a.id',
            [$this->school['school_id'], $type],
        );
    }

    private function alertSms(int $alertId): int
    {
        return (int) $this->db->value("SELECT COUNT(*) FROM sms_log WHERE subject_type = 'alert' AND subject_id = ?", [$alertId]);
    }

    public function testAnExpiryOpensOneAlertAndEachNoticeGoesOncePerPerson(): void
    {
        $this->instructor('Ann');
        $this->instructor('Ben');
        $manager = $this->staff('branch_manager', $this->school['branch_id'], 'Mary');
        $other = $this->actingAs($this->school['owner_id'])->get(BranchService::class)->create(['name' => 'Far branch']);
        $farManager = $this->staff('branch_manager', $other, 'Faith');

        $this->vehicle('TST 101A', 'B2', null, ['insurance_expires_on' => $this->day(20)]);
        $alerts = $this->alerts('insurance_expiry');
        self::assertCount(1, $alerts, 'saving the car opens the alert at once');
        $id = (int) $alerts[0]['id'];
        self::assertSame(0, $this->alertSms($id), 'saving a car sends no SMS');

        $this->sync();
        $this->sync();
        self::assertCount(1, $this->alerts('insurance_expiry'));
        $phones = array_column($this->db->all("SELECT s.phone FROM sms_log s WHERE s.subject_type = 'alert' AND s.subject_id = ?", [$id]), 'phone');
        self::assertCount(2, $phones, 'owner and branch manager, once each');
        $managerPhone = (string) $this->db->value('SELECT phone FROM users WHERE id = ?', [$manager]);
        $farPhone = (string) $this->db->value('SELECT phone FROM users WHERE id = ?', [$farManager]);
        self::assertContains(\App\Support\Phone::normalise($managerPhone), $phones);
        self::assertNotContains(\App\Support\Phone::normalise($farPhone), $phones);
        self::assertStringContainsString('TST 101A', (string) $this->db->value("SELECT message FROM sms_log WHERE subject_type = 'alert' AND subject_id = ? LIMIT 1", [$id]));
        self::assertNotNull($this->db->value('SELECT first_notice_sent_at FROM alerts WHERE id = ?', [$id]));
        self::assertNull($this->db->value('SELECT final_notice_sent_at FROM alerts WHERE id = ?', [$id]));

        // A date first seen with 7 days or less gets only the final notice.
        $this->vehicle('TST 102A', 'B2', null, ['inspection_expires_on' => $this->day(3)]);
        $this->sync();
        $inspection = $this->alerts('inspection_expiry');
        self::assertCount(1, $inspection);
        self::assertSame(2, $this->alertSms((int) $inspection[0]['id']));
        $row = $this->db->one('SELECT first_notice_sent_at, final_notice_sent_at FROM alerts WHERE id = ?', [$inspection[0]['id']]);
        self::assertNotNull($row['final_notice_sent_at']);
        self::assertNotNull($row['first_notice_sent_at']);
    }

    public function testRenewingClosesTheAlertAndAClosedAlertDoesNotReopen(): void
    {
        $this->instructor('Ann');
        $this->instructor('Ben');
        $car = $this->vehicle('TST 201A', 'B2', null, ['insurance_expires_on' => $this->day(10)]);
        self::assertCount(1, $this->alerts('insurance_expiry'));
        $this->actingAs($this->school['owner_id'])->get(VehicleService::class)->update($car, [
            'plate' => 'TST 201A', 'branch_id' => (string) $this->school['branch_id'], 'licence_class_id' => (string) $this->lookup('licence_classes', 'B2'),
            'insurance_expires_on' => $this->day(365),
        ]);
        self::assertCount(0, $this->alerts('insurance_expiry'));
        $closed = $this->alerts('insurance_expiry', false);
        self::assertCount(1, $closed);
        self::assertNull($closed[0]['resolved_by_user_id'], 'closed by itself');

        $this->vehicle('TST 202A', 'B2', null, ['inspection_expires_on' => $this->day(-2)]);
        $alert = $this->alerts('inspection_expiry')[0];
        $this->signIn($this->school['owner_id']);
        $this->assertStatus(200, $this->get($this->base . '/compliance/' . $alert['id'] . '/resolve'));
        $this->assertStatus(422, $this->request('POST', $this->base . '/compliance/' . $alert['id'] . '/resolve', ['resolution_note' => '']));
        $this->assertStatus(303, $this->request('POST', $this->base . '/compliance/' . $alert['id'] . '/resolve', ['resolution_note' => 'Booked for inspection on Monday']));
        $row = $this->db->one('SELECT resolved_at, resolved_by_user_id, resolution_note FROM alerts WHERE id = ?', [$alert['id']]);
        self::assertNotNull($row['resolved_at']);
        self::assertSame($this->school['owner_id'], (int) $row['resolved_by_user_id']);
        $this->sync();
        self::assertCount(0, $this->alerts('inspection_expiry'), 'a closed alert for the same date stays closed');
        self::assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM audit_log l JOIN audit_actions a ON a.id = l.audit_action_id WHERE a.code = 'resolve' AND l.subject_type = 'alert' AND l.subject_id = ?", [$alert['id']]));
    }

    public function testDeletingTheCarOrDeactivatingTheInstructorClosesTheirAlerts(): void
    {
        $this->instructor('Ben');
        $car = $this->vehicle('TST 301A', 'B2', null, ['insurance_expires_on' => $this->day(5)]);
        $teacher = $this->instructor('Ann');
        $this->db->run('UPDATE instructors SET licence_expires_on = ? WHERE id = ?', [$this->day(15), $teacher['instructor_id']]);
        $this->sync(false);
        self::assertCount(1, $this->alerts('insurance_expiry'));
        self::assertCount(1, $this->alerts('instructor_licence_expiry'));

        $c = $this->actingAs($this->school['owner_id']);
        $c->get(VehicleService::class)->delete($car);
        $c->get(\App\Services\InstructorService::class)->setActive($teacher['instructor_id'], false);
        self::assertCount(0, $this->alerts('insurance_expiry'));
        self::assertCount(0, $this->alerts('instructor_licence_expiry'));
    }

    public function testABranchShortOfInstructorsGetsAnAlertThatClosesByItself(): void
    {
        $this->sync(false);
        $alerts = $this->alerts('instructor_count');
        self::assertCount(1, $alerts);
        self::assertSame($this->school['branch_id'], (int) $alerts[0]['branch_id']);

        $this->signIn($this->school['owner_id']);
        $page = $this->get($this->base . '/compliance');
        $this->assertStatus(200, $page);
        self::assertStringContainsString('Needs 2 more', $page->body);
        $this->assertStatus(422, $this->request('POST', $this->base . '/compliance/' . $alerts[0]['id'] . '/resolve', ['resolution_note' => 'Hiring']));

        $this->instructor('Ann');
        self::assertCount(1, $this->alerts('instructor_count'), 'one instructor is not enough');
        $teacher = $this->instructor('Ben');
        self::assertCount(0, $this->alerts('instructor_count'));

        // An expired licence doesn't count as qualified.
        $this->db->run('UPDATE instructors SET licence_expires_on = ? WHERE id = ?', [$this->day(-1), $teacher['instructor_id']]);
        $this->sync(false);
        self::assertCount(1, $this->alerts('instructor_count'));
        self::assertCount(2, $this->alerts('instructor_count', false), 'a new alert, the closed one stays closed');
    }

    public function testSchoolLicenceAlertsGoOnlyToStaffCoveringAllBranches(): void
    {
        $this->instructor('Ann');
        $this->instructor('Ben');
        $this->staff('branch_manager', $this->school['branch_id'], 'Mary');
        $this->signIn($this->school['owner_id']);
        $this->assertStatus(303, $this->request('POST', $this->base . '/compliance/licence', ['ntsa_licence_no' => 'TEST/LIC/1', 'licence_expires_on' => $this->day(25)]));
        $alerts = $this->alerts('school_licence_expiry');
        self::assertCount(1, $alerts);
        self::assertNull($alerts[0]['branch_id']);
        $this->sync();
        self::assertSame(1, $this->alertSms((int) $alerts[0]['id']), 'only the owner covers all branches');

        // Switching alert SMS off stops new notices.
        $this->actingAs($this->school['owner_id'])->get(\App\Repositories\SettingRepository::class)->set('alert_sms_enabled', '0');
        $this->vehicle('TST 401A', 'B2', null, ['insurance_expires_on' => $this->day(4)]);
        $this->sync();
        self::assertSame(0, $this->alertSms((int) $this->alerts('insurance_expiry')[0]['id']));
    }

    public function testCompliancePageNeedsPermissionAndKeepsSchoolsApart(): void
    {
        $this->vehicle('TST 501A', 'B2', null, ['insurance_expires_on' => $this->day(9)]);
        $alert = $this->alerts('insurance_expiry')[0];

        $instructor = $this->instructor('Ann');
        $this->signIn($instructor['user_id']);
        $this->assertStatus(403, $this->get($this->base . '/compliance'));
        $this->assertStatus(403, $this->request('POST', $this->base . '/compliance/' . $alert['id'] . '/resolve', ['resolution_note' => 'x']));

        $manager = $this->staff('branch_manager', $this->school['branch_id'], 'Mary');
        $this->signIn($manager);
        $page = $this->get($this->base . '/compliance');
        $this->assertStatus(200, $page);
        self::assertStringContainsString('TST 501A', $page->body);
        $this->assertStatus(403, $this->request('POST', $this->base . '/compliance/licence', ['licence_expires_on' => $this->day(100)]));
        $this->assertStatus(303, $this->request('POST', $this->base . '/compliance/check'));

        $otherSchool = $this->createSchool('Other School');
        $this->signIn($otherSchool['owner_id']);
        $otherBase = '/s/' . $otherSchool['slug'] . '/app';
        $this->assertStatus(404, $this->get($otherBase . '/compliance/' . $alert['id'] . '/resolve'));
        self::assertStringNotContainsString('TST 501A', $this->get($otherBase . '/compliance')->body);
    }

    public function testThePlanCarLimitStopsAddingAndRestoringCars(): void
    {
        $ids = [];
        for ($i = 1; $i <= 5; $i++) {
            $ids[] = $this->vehicle('TST 60' . $i . 'A');
        }
        $this->signIn($this->school['owner_id']);
        $blocked = $this->request('POST', $this->base . '/cars', [
            'plate' => 'TST 606A', 'branch_id' => (string) $this->school['branch_id'], 'licence_class_id' => (string) $this->lookup('licence_classes', 'B2'),
        ]);
        $this->assertStatus(422, $blocked);
        self::assertStringContainsString('Standard plan allows 5 cars', $blocked->body);

        $this->assertStatus(303, $this->request('POST', $this->base . '/cars/' . $ids[0] . '/delete'));
        $this->vehicle('TST 607A');
        $this->assertStatus(303, $this->request('POST', $this->base . '/cars/' . $ids[0] . '/restore'));
        self::assertNotNull($this->db->value('SELECT deleted_at FROM vehicles WHERE id = ?', [$ids[0]]), 'still deleted');
    }

    public function testAMaskedSmsSentLaterFromTheQueueKeepsOnlyTheMaskedCopy(): void
    {
        $sms = $this->actingAs($this->school['owner_id'])->get(SmsService::class);
        $id = $sms->queue('one_time_code', '0712000001', 'Your code is 123456', 'learner', 1, null, null, 'Your code is ******');
        self::assertNotNull($id);
        self::assertStringContainsString('123456', (string) $this->db->value('SELECT message FROM sms_log WHERE id = ?', [$id]));
        self::assertSame('sent', $sms->deliver($id));
        $row = $this->db->one('SELECT message, masked_message FROM sms_log WHERE id = ?', [$id]);
        self::assertSame('Your code is ******', $row['message']);
        self::assertNull($row['masked_message']);
    }
}

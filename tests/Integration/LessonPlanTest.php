<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\CourseService;
use App\Services\LearnerService;
use App\Services\EnrolmentService;
use App\Services\LessonService;

/**
 * Course lesson plans: per-type counts, flag-driven booking rules, the
 * theory-first warning, extra lessons and per-type progress.
 * See docs/12-lessons-and-fleet.md#lesson-types-and-course-plans.
 */
final class LessonPlanTest extends LessonsTestCase
{
    private const DAY = '2027-04-05';

    /** @return array<string, string> */
    private function slot(int $enrolmentId, string $typeCode, int $instructorId, ?int $vehicleId, string $time): array
    {
        return [
            'enrolment_id' => (string) $enrolmentId,
            'lesson_type_id' => (string) $this->lookup('lesson_types', $typeCode),
            'instructor_id' => (string) $instructorId,
            'vehicle_id' => $vehicleId === null ? '' : (string) $vehicleId,
            'date' => self::DAY,
            'start_time' => $time,
            'minutes' => '60',
        ];
    }

    private function planInput(array $counts): array
    {
        $plan = [];
        foreach ($counts as $code => $count) {
            $plan[$this->lookup('lesson_types', $code)] = ['count' => (string) $count, 'minutes' => ''];
        }
        return ['plan' => $plan];
    }

    private function noPdlEnrolment(int $courseId): int
    {
        $c = $this->actingAs($this->school['owner_id']);
        $learnerId = $c->get(LearnerService::class)->create([
            'branch_id' => (string) $this->school['branch_id'], 'first_name' => 'No', 'last_name' => 'Pdl',
            'phone' => $this->uniquePhone(),
        ])['id'];
        return $c->get(EnrolmentService::class)->create($learnerId, [
            'course_id' => (string) $courseId, 'starts_on' => '2027-01-05',
            'payment_plan_type_id' => (string) $this->lookup('payment_plan_types', 'pay_as_you_go'),
        ]);
    }

    public function testThePlanDecidesTheCourseTotalAndFlatLessonsBackfillToPractical(): void
    {
        $this->signIn($this->school['owner_id']);
        $c = $this->actingAs($this->school['owner_id'])->get(CourseService::class);
        $id = $c->create([
            'name' => 'Mixed course', 'licence_class_id' => (string) $this->lookup('licence_classes', 'B2'), 'price' => '10000',
        ] + $this->planInput(['theory' => 6, 'yard' => 8, 'practical' => 16, 'mock_test' => 2]));

        self::assertSame(30, (int) $this->db->value('SELECT lessons FROM courses WHERE id = ?', [$id]), 'Mock tests are not counted.');
        $rows = array_map('intval', array_column($this->db->all('SELECT lt.code, p.lesson_count FROM course_lesson_plans p JOIN lesson_types lt ON lt.id = p.lesson_type_id WHERE p.course_id = ? AND p.deleted_at IS NULL', [$id]), 'lesson_count', 'code'));
        ksort($rows);
        self::assertSame(['mock_test' => 2, 'practical' => 16, 'theory' => 6, 'yard' => 8], $rows);

        // The old flat input becomes one practical row, like the migration backfill.
        $flat = $c->create(['name' => 'Flat course', 'licence_class_id' => (string) $this->lookup('licence_classes', 'B2'), 'price' => '8000', 'lessons' => '20']);
        self::assertSame(20, (int) $this->db->value('SELECT lessons FROM courses WHERE id = ?', [$flat]));
        self::assertSame('20', (string) $this->db->value(
            'SELECT p.lesson_count FROM course_lesson_plans p JOIN lesson_types lt ON lt.id = p.lesson_type_id WHERE p.course_id = ? AND lt.code = ?',
            [$flat, 'practical'],
        ));

        // Validation: a plan with nothing that counts is refused.
        try {
            $c->create(['name' => 'Empty plan', 'licence_class_id' => (string) $this->lookup('licence_classes', 'B2'), 'price' => '8000']
                + $this->planInput(['mock_test' => 2]));
            self::fail('A plan of only mock tests should not save.');
        } catch (\App\Core\ValidationException $e) {
            self::assertArrayHasKey('plan', $e->errors);
        }
    }

    public function testBookingRulesReadTheTypeFlags(): void
    {
        $peter = $this->instructor('Peter');
        $car = $this->vehicle('KDA 900P');
        $courseId = $this->actingAs($this->school['owner_id'])->get(CourseService::class)->create([
            'name' => 'Flags course', 'licence_class_id' => (string) $this->lookup('licence_classes', 'B2'), 'price' => '10000',
        ] + $this->planInput(['theory' => 2, 'yard' => 2, 'practical' => 2]));
        $enrolment = $this->noPdlEnrolment($courseId);
        $this->signIn($this->school['owner_id']);

        // Yard needs a car but not a PDL; the flag says so.
        $this->assertStatus(303, $this->request('POST', $this->base . '/lessons', $this->slot($enrolment, 'yard', $peter['instructor_id'], $car, '08:00')), 'Yard books without a PDL.');
        $this->assertStatus(303, $this->request('POST', $this->base . '/lessons', $this->slot($enrolment, 'theory', $peter['instructor_id'], null, '09:30')), 'Theory needs no car.');
        $r = $this->request('POST', $this->base . '/lessons', $this->slot($enrolment, 'practical', $peter['instructor_id'], $car, '11:00'));
        $this->assertStatus(422, $r);
        self::assertStringContainsString('provisional driving licence', $r->body);
    }

    public function testTheoryBeforeRoadWarnsOrBlocksBySetting(): void
    {
        $peter = $this->instructor('Peter');
        $car = $this->vehicle('KDA 800T');
        $courseId = $this->actingAs($this->school['owner_id'])->get(CourseService::class)->create([
            'name' => 'Order course', 'licence_class_id' => (string) $this->lookup('licence_classes', 'B2'), 'price' => '10000',
        ] + $this->planInput(['theory' => 2, 'yard' => 2, 'practical' => 2]));
        $enrolment = $this->enrolmentWithCourse($courseId);
        $this->signIn($this->school['owner_id']);

        // Default warn: the road lesson books and the flash explains why.
        $r = $this->request('POST', $this->base . '/lessons', $this->slot($enrolment, 'practical', $peter['instructor_id'], $car, '10:00'));
        $this->assertStatus(303, $r);
        self::assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM lessons WHERE enrolment_id = ?', [$enrolment]));

        // Block mode refuses it.
        $this->db->run("UPDATE settings SET value = 'block' WHERE school_id = ? AND setting_key = 'road_before_theory'", [$this->school['school_id']]);
        $this->db->run("INSERT INTO settings (school_id, setting_key, value, created_at, updated_at)
                        SELECT ?, 'road_before_theory', 'block', NOW(), NOW() FROM DUAL
                        WHERE NOT EXISTS (SELECT 1 FROM settings WHERE school_id = ? AND setting_key = 'road_before_theory')",
            [$this->school['school_id'], $this->school['school_id']]);
        $r = $this->request('POST', $this->base . '/lessons', $this->slot($enrolment, 'practical', $peter['instructor_id'], $car, '13:00'));
        $this->assertStatus(422, $r);
        self::assertStringContainsString('theory lessons', $r->body);
    }

    public function testLessonsPastThePlanAreFlaggedExtra(): void
    {
        $peter = $this->instructor('Peter');
        $car = $this->vehicle('KDA 700X');
        $courseId = $this->actingAs($this->school['owner_id'])->get(CourseService::class)->create([
            'name' => 'Small plan', 'licence_class_id' => (string) $this->lookup('licence_classes', 'B2'), 'price' => '10000',
        ] + $this->planInput(['practical' => 1]));
        $enrolment = $this->enrolmentWithCourse($courseId);
        $this->signIn($this->school['owner_id']);

        $this->assertStatus(303, $this->request('POST', $this->base . '/lessons', $this->slot($enrolment, 'practical', $peter['instructor_id'], $car, '10:00')));
        self::assertSame('0', (string) $this->db->value('SELECT is_extra FROM lessons ORDER BY id DESC LIMIT 1'));
        $this->assertStatus(303, $this->request('POST', $this->base . '/lessons', $this->slot($enrolment, 'practical', $peter['instructor_id'], $car, '13:00')));
        self::assertSame('1', (string) $this->db->value('SELECT is_extra FROM lessons ORDER BY id DESC LIMIT 1'), 'A lesson past the plan is a billable extra.');
    }

    public function testProgressCountsPerTypeAndSuggestsAMockTest(): void
    {
        $peter = $this->instructor('Peter');
        $car = $this->vehicle('KDA 600M');
        $courseId = $this->actingAs($this->school['owner_id'])->get(CourseService::class)->create([
            'name' => 'Progress course', 'licence_class_id' => (string) $this->lookup('licence_classes', 'B2'), 'price' => '10000',
        ] + $this->planInput(['theory' => 1, 'practical' => 1]));
        $enrolment = $this->enrolmentWithCourse($courseId);
        $learnerId = (int) $this->db->value('SELECT learner_id FROM enrolments WHERE id = ?', [$enrolment]);
        $this->signIn($this->school['owner_id']);

        $yesterday = gmdate('Y-m-d', time() - 86400);
        $this->assertStatus(303, $this->request('POST', $this->base . '/lessons', ['date' => $yesterday] + $this->slot($enrolment, 'theory', $peter['instructor_id'], null, '08:00')));
        $theoryId = (int) $this->db->value('SELECT MAX(id) FROM lessons');
        $this->assertStatus(303, $this->request('POST', $this->base . '/lessons/' . $theoryId . '/done'));

        $learnerPage = $this->get($this->base . '/learners/' . $learnerId);
        $this->assertStatus(200, $learnerPage);
        self::assertStringContainsString('>1/1</p>', $learnerPage->body, 'Theory 1/1');
        self::assertStringContainsString('>0/1</p>', $learnerPage->body, 'Practical 0/1');
        self::assertStringNotContainsString('Book a mock test', $learnerPage->body, 'Not all counted lessons are done yet.');

        $this->assertStatus(303, $this->request('POST', $this->base . '/lessons', ['date' => $yesterday] + $this->slot($enrolment, 'practical', $peter['instructor_id'], $car, '10:00')));
        $roadId = (int) $this->db->value('SELECT MAX(id) FROM lessons');
        $this->assertStatus(303, $this->request('POST', $this->base . '/lessons/' . $roadId . '/done'));

        $learnerPage = $this->get($this->base . '/learners/' . $learnerId);
        self::assertStringContainsString('Book a mock test', $learnerPage->body);
    }

    public function testSettingTheTestDateWarnsAboutTheMockScore(): void
    {
        $peter = $this->instructor('Peter');
        $car = $this->vehicle('KDA 500S');
        $courseId = $this->actingAs($this->school['owner_id'])->get(CourseService::class)->create([
            'name' => 'Mock course', 'licence_class_id' => (string) $this->lookup('licence_classes', 'B2'), 'price' => '10000',
        ] + $this->planInput(['practical' => 1]));
        $enrolment = $this->enrolmentWithCourse($courseId);
        $learnerId = (int) $this->db->value('SELECT learner_id FROM enrolments WHERE id = ?', [$enrolment]);
        $this->signIn($this->school['owner_id']);

        $setTestDate = function (string $date) use ($enrolment, $learnerId) {
            $this->assertStatus(303, $this->request('POST', $this->base . '/enrolments/' . $enrolment, [
                'starts_on' => '2027-01-05',
                'enrolment_status_id' => (string) $this->lookup('enrolment_statuses', 'active'),
                'payment_plan_type_id' => (string) $this->lookup('payment_plan_types', 'pay_as_you_go'),
                'test_date' => $date,
                'test_result_id' => '',
            ]));
            return $this->get($this->base . '/learners/' . $learnerId);
        };
        $mock = function (int $score, string $time) use ($enrolment, $peter, $car): void {
            $yesterday = gmdate('Y-m-d', time() - 86400);
            $this->assertStatus(303, $this->request('POST', $this->base . '/lessons', ['date' => $yesterday] + $this->slot($enrolment, 'mock_test', $peter['instructor_id'], $car, $time)));
            $id = (int) $this->db->value('SELECT MAX(id) FROM lessons');
            $this->assertStatus(303, $this->request('POST', $this->base . '/lessons/' . $id . '/done', ['score' => (string) $score]));
        };

        self::assertStringContainsString('No mock test is done yet', $setTestDate('2027-06-01')->body);
        $mock(60, '08:00');
        self::assertStringContainsString('best mock score is 60/100', $setTestDate('2027-06-02')->body);
        $mock(80, '10:00');
        $page = $setTestDate('2027-06-03');
        self::assertStringNotContainsString('No mock test is done yet', $page->body);
        self::assertStringNotContainsString('mock score is', $page->body);
    }

    private function enrolmentWithCourse(int $courseId): int
    {
        $c = $this->actingAs($this->school['owner_id']);
        $learnerId = $c->get(LearnerService::class)->create([
            'branch_id' => (string) $this->school['branch_id'], 'first_name' => 'Plan', 'last_name' => 'Learner',
            'phone' => $this->uniquePhone(),
            'provisional_licence_no' => 'PDL/' . random_int(10000, 99999), 'provisional_expires_on' => '2099-12-31',
        ])['id'];
        return $c->get(EnrolmentService::class)->create($learnerId, [
            'course_id' => (string) $courseId, 'starts_on' => '2027-01-05',
            'payment_plan_type_id' => (string) $this->lookup('payment_plan_types', 'pay_as_you_go'),
        ]);
    }
}

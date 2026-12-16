<?php

declare(strict_types=1);

namespace Tests\Integration;

/** Lesson booking: clash checks, travel buffer, class and expiry rules, own-lesson completion and scope. */
final class LessonTest extends LessonsTestCase
{
    private const DAY = '2027-03-01';

    /** @return array<string, string> */
    private function slot(int $enrolmentId, int $instructorId, ?int $vehicleId, string $time, int $minutes = 60, array $extra = []): array
    {
        return $extra + [
            'enrolment_id' => (string) $enrolmentId,
            'lesson_type_id' => (string) $this->lookup('lesson_types', 'practical'),
            'instructor_id' => (string) $instructorId,
            'vehicle_id' => $vehicleId === null ? '' : (string) $vehicleId,
            'date' => self::DAY,
            'start_time' => $time,
            'minutes' => (string) $minutes,
        ];
    }

    private function lessonCount(): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM lessons WHERE school_id = ?', [$this->school['school_id']]);
    }

    public function testBookingChecksClashesOnInstructorCarAndLearnerWithTheTravelBuffer(): void
    {
        $peter = $this->instructor('Peter');
        $mary = $this->instructor('Mary');
        $car = $this->vehicle('KDA 100A');
        $car2 = $this->vehicle('KDA 200B');
        $ann = $this->enrolment('B2', 'Ann');
        $ben = $this->enrolment('B2', 'Ben');
        $this->signIn($this->school['owner_id']);

        $form = $this->get($this->base . '/lessons/new?enrolment=' . $ann . '&date=' . self::DAY . '&time=10:00');
        $this->assertStatus(200, $form);
        self::assertStringContainsString('Ann', $form->body);
        self::assertStringContainsString('KDA 100A', $form->body);

        $search = $this->get($this->base . '/lessons/new?q=Ann', ['hx-request' => 'true', 'hx-target' => 'enrolment-results']);
        $this->assertStatus(200, $search);
        self::assertStringContainsString('name="enrolment_id" value="' . $ann . '"', $search->body);
        self::assertStringNotContainsString('value="' . $ben . '"', $search->body);
        self::assertStringNotContainsString('<html', $search->body);

        $this->assertStatus(303, $this->request('POST', $this->base . '/lessons', $this->slot($ann, $peter['instructor_id'], $car, '10:00')));
        self::assertSame(1, $this->lessonCount());
        $lessonId = (int) $this->db->value('SELECT MAX(id) FROM lessons WHERE school_id = ?', [$this->school['school_id']]);
        self::assertSame('2027-03-01 07:00:00', $this->db->value('SELECT starts_at FROM lessons WHERE id = ?', [$lessonId]), 'Stored in UTC.');

        $buffer = $this->request('POST', $this->base . '/lessons', $this->slot($ben, $peter['instructor_id'], $car2, '11:05'));
        $this->assertStatus(422, $buffer);
        self::assertStringContainsString('already has a lesson from 10:00 to 11:00', $buffer->body);
        self::assertStringContainsString('15-minute travel buffer', $buffer->body);
        self::assertStringContainsString('Book anyway', $buffer->body);

        $this->assertStatus(303, $this->request('POST', $this->base . '/lessons', $this->slot($ben, $peter['instructor_id'], $car2, '11:15')), 'After the buffer is fine.');

        $carClash = $this->request('POST', $this->base . '/lessons', $this->slot($ben, $mary['instructor_id'], $car, '09:30'));
        $this->assertStatus(422, $carClash);
        self::assertStringContainsString('KDA 100A is booked from 10:00 to 11:00', $carClash->body);

        $learnerClash = $this->request('POST', $this->base . '/lessons', $this->slot($ann, $mary['instructor_id'], $car2, '10:30', 30));
        $this->assertStatus(422, $learnerClash);
        self::assertStringContainsString('Ann Learner already has a lesson', $learnerClash->body);
        self::assertSame(2, $this->lessonCount());

        $anyway = $this->request('POST', $this->base . '/lessons', $this->slot($ben, $mary['instructor_id'], $car, '09:30', 60, ['override' => '1']));
        $this->assertStatus(303, $anyway);
        self::assertSame(3, $this->lessonCount());
        self::assertSame(1, (int) $this->db->value(
            "SELECT COUNT(*) FROM audit_log a JOIN audit_actions aa ON aa.id = a.audit_action_id WHERE a.school_id = ? AND aa.code = 'override_clash'",
            [$this->school['school_id']],
        ));

        $this->assertStatus(200, $this->get($this->base . '/lessons/' . $lessonId));
        $learnerPage = $this->get($this->base . '/learners/' . $this->db->value('SELECT learner_id FROM enrolments WHERE id = ?', [$ann]));
        self::assertStringContainsString('0 done, 20 left of 20', $learnerPage->body);
        self::assertStringContainsString('Book lesson', $learnerPage->body);
    }

    public function testTheBufferFollowsTheSchoolSetting(): void
    {
        $peter = $this->instructor('Peter');
        $car = $this->vehicle('KDA 100A');
        $car2 = $this->vehicle('KDA 200B');
        $ann = $this->enrolment('B2', 'Ann');
        $ben = $this->enrolment('B2', 'Ben');
        $this->db->run("INSERT INTO settings (school_id, setting_key, value, created_at, updated_at) VALUES (?, 'lesson_buffer_minutes', '0', NOW(), NOW())
                        ON DUPLICATE KEY UPDATE value = '0'", [$this->school['school_id']]);
        $this->signIn($this->school['owner_id']);
        $this->assertStatus(303, $this->request('POST', $this->base . '/lessons', $this->slot($ann, $peter['instructor_id'], $car, '10:00')));
        $this->assertStatus(303, $this->request('POST', $this->base . '/lessons', $this->slot($ben, $peter['instructor_id'], $car2, '11:00')), 'Back to back with no buffer.');
    }

    public function testBookingRulesForClassCarExpiryAndTheory(): void
    {
        $peter = $this->instructor('Peter', ['B2']);
        $truck = $this->vehicle('KCA 300C', 'C1');
        $expired = $this->vehicle('KDB 400D', 'B2', null, ['insurance_expires_on' => '2027-02-01']);
        $offRoad = $this->vehicle('KDC 500E');
        $this->db->run('UPDATE vehicles SET is_active = 0 WHERE id = ?', [$offRoad]);
        $ann = $this->enrolment('B2', 'Ann');
        $truckLearner = $this->enrolment('C1', 'Tom');
        $this->signIn($this->school['owner_id']);

        $r = $this->request('POST', $this->base . '/lessons', $this->slot($ann, $peter['instructor_id'], $truck, '10:00'));
        $this->assertStatus(422, $r);
        self::assertStringContainsString('is a class C1 car', $r->body);

        $r = $this->request('POST', $this->base . '/lessons', $this->slot($ann, $peter['instructor_id'], $expired, '10:00'));
        $this->assertStatus(422, $r);
        self::assertStringContainsString('insurance expired on 1 Feb 2027', $r->body);

        $r = $this->request('POST', $this->base . '/lessons', $this->slot($ann, $peter['instructor_id'], $offRoad, '10:00'));
        $this->assertStatus(422, $r);
        self::assertStringContainsString('off the road', $r->body);

        $r = $this->request('POST', $this->base . '/lessons', $this->slot($ann, $peter['instructor_id'], null, '10:00'));
        $this->assertStatus(422, $r);
        self::assertStringContainsString('Choose a car', $r->body);

        $r = $this->request('POST', $this->base . '/lessons', $this->slot($truckLearner, $peter['instructor_id'], $truck, '10:00'));
        $this->assertStatus(422, $r);
        self::assertStringContainsString('does not teach class C1', $r->body);

        $theory = $this->slot($ann, $peter['instructor_id'], null, '10:00', 45, ['lesson_type_id' => (string) $this->lookup('lesson_types', 'theory')]);
        $this->assertStatus(303, $this->request('POST', $this->base . '/lessons', $theory), 'Theory needs no car.');
        self::assertSame(1, $this->lessonCount());

        $this->db->run("UPDATE enrolments SET enrolment_status_id = ? WHERE id = ?", [$this->lookup('enrolment_statuses', 'withdrawn'), $ann]);
        $r = $this->request('POST', $this->base . '/lessons', $this->slot($ann, $peter['instructor_id'], null, '14:00', 45, ['lesson_type_id' => $theory['lesson_type_id']]));
        $this->assertStatus(422, $r);
        self::assertStringContainsString('only be booked for active enrolments', $r->body);
    }

    public function testMovingMissedAndCancelledLessons(): void
    {
        $peter = $this->instructor('Peter');
        $car = $this->vehicle('KDA 100A');
        $ann = $this->enrolment('B2', 'Ann');
        $ben = $this->enrolment('B2', 'Ben');
        $this->signIn($this->school['owner_id']);
        $this->request('POST', $this->base . '/lessons', $this->slot($ann, $peter['instructor_id'], $car, '10:00'));
        $first = (int) $this->db->value('SELECT MAX(id) FROM lessons WHERE school_id = ?', [$this->school['school_id']]);
        $this->request('POST', $this->base . '/lessons', $this->slot($ben, $peter['instructor_id'], $car, '14:00'));
        $second = (int) $this->db->value('SELECT MAX(id) FROM lessons WHERE school_id = ?', [$this->school['school_id']]);

        $this->assertStatus(200, $this->get($this->base . '/lessons/' . $first . '/move'));
        $clash = $this->request('POST', $this->base . '/lessons/' . $first . '/move', ['date' => self::DAY, 'start_time' => '13:30', 'minutes' => '60', 'instructor_id' => (string) $peter['instructor_id'], 'vehicle_id' => (string) $car]);
        $this->assertStatus(422, $clash);
        $this->assertStatus(303, $this->request('POST', $this->base . '/lessons/' . $first . '/move', ['date' => self::DAY, 'start_time' => '08:00', 'minutes' => '90', 'instructor_id' => (string) $peter['instructor_id'], 'vehicle_id' => (string) $car]));
        self::assertSame('2027-03-01 06:30:00', $this->db->value('SELECT ends_at FROM lessons WHERE id = ?', [$first]));

        $drop = $this->request('POST', $this->base . '/lessons/' . $first . '/drop', ['starts_at' => self::DAY . ' 14:30']);
        $this->assertStatus(422, $drop, 'Drag onto a busy slot is refused.');
        self::assertStringContainsString('already has a lesson', $drop->body);
        $this->assertStatus(200, $this->request('POST', $this->base . '/lessons/' . $first . '/drop', ['starts_at' => self::DAY . ' 16:00']));
        self::assertSame('2027-03-01 13:00:00', $this->db->value('SELECT starts_at FROM lessons WHERE id = ?', [$first]));
        self::assertSame('2027-03-01 14:30:00', $this->db->value('SELECT ends_at FROM lessons WHERE id = ?', [$first]), 'Keeps its length.');

        $this->assertStatus(303, $this->request('POST', $this->base . '/lessons/' . $second . '/cancel'));
        self::assertSame('cancelled', $this->db->value('SELECT st.code FROM lessons l JOIN lesson_statuses st ON st.id = l.lesson_status_id WHERE l.id = ?', [$second]));
        $this->assertStatus(422, $this->request('POST', $this->base . '/lessons/' . $second . '/missed'), 'A cancelled lesson stays cancelled.');
        $this->assertStatus(303, $this->request('POST', $this->base . '/lessons', $this->slot($ben, $peter['instructor_id'], $car, '14:00')), 'A cancelled lesson frees the slot.');

        $this->assertStatus(422, $this->request('POST', $this->base . '/lessons/' . $first . '/done'), 'Not before it starts.');
        $this->assertStatus(303, $this->request('POST', $this->base . '/lessons/' . $first . '/missed'));
    }

    public function testInstructorsCompleteOnlyTheirOwnLessons(): void
    {
        $peter = $this->instructor('Peter');
        $mary = $this->instructor('Mary');
        $car = $this->vehicle('KDA 100A');
        $ann = $this->enrolment('B2', 'Ann');
        $yesterday = gmdate('Y-m-d', time() - 86400);
        $this->signIn($this->school['owner_id']);
        $this->assertStatus(303, $this->request('POST', $this->base . '/lessons', ['date' => $yesterday] + $this->slot($ann, $peter['instructor_id'], $car, '10:00')));
        $id = (int) $this->db->value('SELECT MAX(id) FROM lessons WHERE school_id = ?', [$this->school['school_id']]);

        $this->signIn($mary['user_id']);
        $this->assertStatus(404, $this->get($this->base . '/lessons/' . $id), "Mary can't see Peter's lesson.");
        $this->assertStatus(404, $this->request('POST', $this->base . '/lessons/' . $id . '/done'));
        $this->assertStatus(403, $this->get($this->base . '/lessons/new'));
        $this->assertStatus(403, $this->request('POST', $this->base . '/lessons/' . $id . '/cancel'));

        $this->signIn($peter['user_id']);
        $page = $this->get($this->base . '/lessons/' . $id);
        $this->assertStatus(200, $page);
        self::assertStringContainsString('Mark done', $page->body);
        self::assertStringContainsString('wa.me/', $page->body);
        $this->assertStatus(303, $this->request('POST', $this->base . '/lessons/' . $id . '/done', ['note' => 'Good clutch control.']));
        self::assertSame('done', $this->db->value('SELECT st.code FROM lessons l JOIN lesson_statuses st ON st.id = l.lesson_status_id WHERE l.id = ?', [$id]));
        self::assertSame('Good clutch control.', $this->db->value('SELECT note FROM lessons WHERE id = ?', [$id]));
        self::assertSame($peter['user_id'], (int) $this->db->value('SELECT completed_by_user_id FROM lessons WHERE id = ?', [$id]));
        $this->assertStatus(303, $this->request('POST', $this->base . '/lessons/' . $id . '/note', ['note' => 'Needs work on hill starts.']));
        $this->assertStatus(403, $this->request('POST', $this->base . '/lessons/' . $id . '/missed'));
    }

    public function testBranchScopeAndOtherSchools(): void
    {
        $other = $this->db->value('SELECT id FROM branches WHERE school_id = ? AND id <> ? LIMIT 1', [$this->school['school_id'], $this->school['branch_id']]);
        if ($other === null) {
            $other = $this->actingAs($this->school['owner_id'])->get(\App\Services\BranchService::class)->create(['name' => 'Second Branch', 'town' => 'Nakuru']);
        }
        $manager = $this->staff('branch_manager', (int) $other, 'Grace');
        $clerk = $this->staff('accounts_clerk', $this->school['branch_id'], 'Clerk');
        $peter = $this->instructor('Peter');
        $car = $this->vehicle('KDA 100A');
        $ann = $this->enrolment('B2', 'Ann');

        $this->signIn($manager);
        $r = $this->request('POST', $this->base . '/lessons', $this->slot($ann, $peter['instructor_id'], $car, '10:00'));
        $this->assertStatus(422, $r, 'A manager of another branch cannot book here.');
        self::assertSame(0, $this->lessonCount());

        $this->signIn($clerk);
        $this->assertStatus(403, $this->request('POST', $this->base . '/lessons', $this->slot($ann, $peter['instructor_id'], $car, '10:00')));

        $this->signIn($this->school['owner_id']);
        $this->request('POST', $this->base . '/lessons', $this->slot($ann, $peter['instructor_id'], $car, '10:00'));
        $id = (int) $this->db->value('SELECT MAX(id) FROM lessons WHERE school_id = ?', [$this->school['school_id']]);
        $this->signIn($manager);
        $this->assertStatus(404, $this->get($this->base . '/lessons/' . $id));

        $elsewhere = $this->createSchool('Other School');
        $this->signIn($elsewhere['owner_id']);
        $this->assertStatus(404, $this->get('/s/' . $elsewhere['slug'] . '/app/lessons/' . $id));
    }
}

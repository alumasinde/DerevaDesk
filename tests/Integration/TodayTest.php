<?php

declare(strict_types=1);

namespace Tests\Integration;

/** The instructor's phone view: today's lessons with the next one first, call links, mark done, the coming week. */
final class TodayTest extends LessonsTestCase
{
    private function bookAt(int $enrolment, int $instructor, int $vehicle, int $startsUtc, int $minutes = 60): int
    {
        $id = (int) $this->db->value('SELECT MAX(id) FROM lessons') + 1;
        $this->db->run(
            'INSERT INTO lessons (school_id, branch_id, enrolment_id, instructor_id, vehicle_id, lesson_type_id, lesson_status_id, starts_at, ends_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())',
            [$this->school['school_id'], $this->school['branch_id'], $enrolment, $instructor, $vehicle,
             $this->lookup('lesson_types', 'practical'), $this->lookup('lesson_statuses', 'booked'),
             gmdate('Y-m-d H:i:s', $startsUtc), gmdate('Y-m-d H:i:s', $startsUtc + $minutes * 60)],
        );
        return (int) $this->db->lastInsertId();
    }

    public function testInstructorSeesTheirDayAndMarksALessonDone(): void
    {
        $peter = $this->instructor('Peter');
        $mary = $this->instructor('Mary');
        $car = $this->vehicle('KDA 100A');
        $car2 = $this->vehicle('KDA 200B');
        $ann = $this->enrolment('B2', 'Ann');
        $ben = $this->enrolment('B2', 'Ben');
        $cat = $this->enrolment('B2', 'Cat');

        // Today in Nairobi: a lesson that has started, one later, and Mary's lesson. Keep inside the local day.
        $localMidnight = (int) strtotime(gmdate('Y-m-d') . ' 00:00:00 UTC') - 3 * 3600;
        if ($localMidnight + 86400 <= time()) {
            $localMidnight += 86400;
        }
        $started = $this->bookAt($ann, $peter['instructor_id'], $car, max($localMidnight, time() - 1800), 60);
        $later = $this->bookAt($ben, $peter['instructor_id'], $car, min($localMidnight + 86400 - 3600, time() + 600), 30);
        $this->bookAt($cat, $mary['instructor_id'], $car2, time() + 600, 30);
        $tomorrow = $this->bookAt($cat, $peter['instructor_id'], $car, $localMidnight + 86400 + 10 * 3600);

        $this->signIn($peter['user_id']);
        $home = $this->get($this->base);
        $this->assertStatus(303, $home, 'Instructors land on their day.');
        self::assertStringEndsWith('/today', $home->headers['Location']);

        $page = $this->get($this->base . '/today');
        $this->assertStatus(200, $page);
        self::assertStringContainsString('Ann Learner', $page->body);
        self::assertStringContainsString('Ben Learner', $page->body);
        self::assertStringNotContainsString('Cat Learner</a></p>', $page->body, "Mary's lesson is not Peter's.");
        self::assertStringContainsString('wa.me/', $page->body);
        self::assertStringContainsString('tel:+', $page->body);
        self::assertStringContainsString('Mark done', $page->body);
        self::assertStringContainsString('Coming week', $page->body);
        self::assertStringContainsString('lessons/' . $tomorrow, $page->body);
        if (time() + 600 < $localMidnight + 86400 - 3600) {
            self::assertLessThan(strpos($page->body, 'lessons/' . $later), strpos($page->body, 'lessons/' . $started), 'Still-open lessons are in time order.');
        }

        $done = $this->request('POST', $this->base . '/lessons/' . $started . '/done', ['note' => 'Parallel parking practised.', 'return' => 'today']);
        $this->assertStatus(303, $done);
        self::assertStringEndsWith('/today', $done->headers['Location']);
        self::assertSame('done', $this->db->value('SELECT st.code FROM lessons l JOIN lesson_statuses st ON st.id = l.lesson_status_id WHERE l.id = ?', [$started]));
        if (time() + 600 < $localMidnight + 86400 - 3600) {
            $this->assertStatus(422, $this->request('POST', $this->base . '/lessons/' . $later . '/done'), 'Not before it starts.');
        }
    }

    public function testStaffWhoAreNotInstructorsAndOwners(): void
    {
        $this->signIn($this->school['owner_id']);
        $this->assertStatus(200, $this->get($this->base), 'The owner keeps the dashboard.');
        $page = $this->get($this->base . '/today');
        $this->assertStatus(200, $page);
        self::assertStringContainsString('not set up as an instructor', $page->body);

        $clerk = $this->staff('accounts_clerk', $this->school['branch_id'], 'Clerk');
        $this->signIn($clerk);
        $this->assertStatus(403, $this->get($this->base . '/today'));
    }
}

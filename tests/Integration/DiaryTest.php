<?php

declare(strict_types=1);

namespace Tests\Integration;

/** The day diary: columns by instructor or car, slots that book, drag targets and branch scope. */
final class DiaryTest extends LessonsTestCase
{
    private const DAY = '2027-03-01';

    private function book(int $enrolment, int $instructor, ?int $vehicle, string $time): int
    {
        $this->assertStatus(303, $this->request('POST', $this->base . '/lessons', [
            'enrolment_id' => (string) $enrolment, 'lesson_type_id' => (string) $this->lookup('lesson_types', 'practical'),
            'instructor_id' => (string) $instructor, 'vehicle_id' => $vehicle === null ? '' : (string) $vehicle,
            'date' => self::DAY, 'start_time' => $time, 'minutes' => '60',
        ]));
        return (int) $this->db->value('SELECT MAX(id) FROM lessons WHERE school_id = ?', [$this->school['school_id']]);
    }

    public function testTheDayShowsLessonsByInstructorAndByCar(): void
    {
        $peter = $this->instructor('Peter');
        $mary = $this->instructor('Mary');
        $car = $this->vehicle('KDA 100A');
        $ann = $this->enrolment('B2', 'Ann');
        $ben = $this->enrolment('B2', 'Ben');
        $this->signIn($this->school['owner_id']);
        $id = $this->book($ann, $peter['instructor_id'], $car, '10:00');
        $cancelled = $this->book($ben, $mary['instructor_id'], $car, '14:00');
        $this->request('POST', $this->base . '/lessons/' . $cancelled . '/cancel');

        $page = $this->get($this->base . '/diary?date=' . self::DAY);
        $this->assertStatus(200, $page);
        self::assertStringContainsString('Ann Learner', $page->body);
        self::assertStringContainsString('10:00–11:00', $page->body);
        self::assertStringContainsString('Mary', $page->body, 'An instructor with no lessons still has a column.');
        self::assertStringNotContainsString('Ben Learner', $page->body, 'Cancelled lessons leave the grid.');
        self::assertStringContainsString('top: 384px; height: 96px;', $page->body, '10:00 is 4 hours after 06:00.');
        self::assertStringContainsString('data-drop-url="' . $this->base . '/lessons/' . $id . '/drop"', $page->body);
        self::assertStringContainsString('lessons/new?date=' . self::DAY . '&amp;time=10:30&amp;instructor=' . $mary['instructor_id'], $page->body);

        $cars = $this->get($this->base . '/diary?date=' . self::DAY . '&view=car', ['hx-request' => 'true', 'hx-target' => 'diary-grid']);
        $this->assertStatus(200, $cars);
        self::assertStringNotContainsString('<html', $cars->body);
        self::assertStringContainsString('KDA 100A', $cars->body);
        self::assertStringContainsString('vehicle=' . $car, $cars->body);

        $other = $this->get($this->base . '/diary?date=2027-03-02');
        self::assertStringNotContainsString('Ann Learner', $other->body);
    }

    public function testScopeAndPermissions(): void
    {
        $peter = $this->instructor('Peter');
        $car = $this->vehicle('KDA 100A');
        $ann = $this->enrolment('B2', 'Ann');
        $this->signIn($this->school['owner_id']);
        $this->book($ann, $peter['instructor_id'], $car, '10:00');
        $second = $this->actingAs($this->school['owner_id'])->get(\App\Services\BranchService::class)->create(['name' => 'Second Branch', 'town' => 'Nakuru']);
        $manager = $this->staff('branch_manager', $second, 'Grace');

        $this->signIn($manager);
        $page = $this->get($this->base . '/diary?date=' . self::DAY);
        $this->assertStatus(200, $page);
        self::assertStringNotContainsString('Ann Learner', $page->body);
        self::assertStringNotContainsString('Peter', $page->body);
        $forced = $this->get($this->base . '/diary?date=' . self::DAY . '&branch=' . $this->school['branch_id']);
        self::assertStringNotContainsString('Ann Learner', $forced->body, 'A branch outside their scope is ignored.');

        $this->signIn($peter['user_id']);
        $this->assertStatus(403, $this->get($this->base . '/diary'));
    }
}

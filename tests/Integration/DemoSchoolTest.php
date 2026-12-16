<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Seeds\DemoSchool;

/** The demo seed runs through the real services and only uses fake names, phones and plates. */
final class DemoSchoolTest extends IntegrationTestCase
{
    public function testDemoSchoolHasFakeFleetLessonsAndRunsOnce(): void
    {
        if ($this->db->value('SELECT id FROM schools WHERE slug = ?', [DemoSchool::SLUG]) !== null) {
            self::markTestSkipped('The demo school is already in this database.');
        }
        $message = (new DemoSchool($this->container()))->create();
        self::assertStringContainsString('Demo school ready', $message);
        $schoolId = (int) $this->db->value('SELECT id FROM schools WHERE slug = ?', [DemoSchool::SLUG]);

        $plates = $this->db->all('SELECT plate FROM vehicles WHERE school_id = ?', [$schoolId]);
        self::assertCount(4, $plates);
        foreach ($plates as $row) {
            self::assertStringStartsWith('DEMO ', $row['plate']);
        }
        self::assertSame(2, (int) $this->db->value('SELECT COUNT(*) FROM instructors WHERE school_id = ?', [$schoolId]));
        foreach ($this->db->all('SELECT phone FROM users WHERE school_id = ?', [$schoolId]) as $row) {
            self::assertStringStartsWith('254700000', $row['phone']);
        }
        self::assertSame(6, (int) $this->db->value('SELECT COUNT(*) FROM lessons WHERE school_id = ?', [$schoolId]));
        self::assertSame(1, (int) $this->db->value(
            "SELECT COUNT(*) FROM lessons l JOIN lesson_statuses s ON s.id = l.lesson_status_id WHERE l.school_id = ? AND s.code = 'done'",
            [$schoolId],
        ));

        self::assertSame('The demo school is already there.', (new DemoSchool($this->container()))->create());
    }
}

<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Seeds\MakiniSchool;

/** The Makini demo seed runs through the real services and can be re-run safely. */
final class MakiniSchoolTest extends IntegrationTestCase
{
    public function testMakiniHasTwoFullBranchesAndReSeedsCleanly(): void
    {
        $message = (new MakiniSchool($this->container()))->create();
        self::assertStringContainsString('Makini Driving School ready', $message);
        $schoolId = (int) $this->db->value('SELECT id FROM schools WHERE slug = ?', [MakiniSchool::SLUG]);

        self::assertSame(2, (int) $this->db->value('SELECT COUNT(*) FROM branches WHERE school_id = ? AND deleted_at IS NULL', [$schoolId]));
        self::assertSame(12, (int) $this->db->value('SELECT COUNT(*) FROM instructors WHERE school_id = ?', [$schoolId]));
        self::assertSame(53, (int) $this->db->value('SELECT COUNT(*) FROM learners WHERE school_id = ?', [$schoolId]));
        self::assertGreaterThanOrEqual(9, (int) $this->db->value('SELECT COUNT(*) FROM courses WHERE school_id = ?', [$schoolId]));
        self::assertGreaterThan(50, (int) $this->db->value('SELECT COUNT(*) FROM lessons WHERE school_id = ?', [$schoolId]));
        self::assertGreaterThan(0, (int) $this->db->value('SELECT COUNT(*) FROM payments WHERE school_id = ?', [$schoolId]));
        self::assertSame(4, (int) $this->db->value('SELECT COUNT(*) FROM online_applications WHERE school_id = ?', [$schoolId]));
        self::assertSame(4, (int) $this->db->value('SELECT COUNT(*) FROM online_enquiries WHERE school_id = ?', [$schoolId]));
        self::assertSame(
            1,
            (int) $this->db->value('SELECT is_published FROM school_public_pages WHERE school_id = ?', [$schoolId]),
        );
        foreach ($this->db->all('SELECT email FROM users WHERE school_id = ? AND email IS NOT NULL', [$schoolId]) as $row) {
            self::assertStringEndsWith('@makinidrivingschool.com', $row['email']);
        }

        // A second run wipes and rebuilds rather than duplicating.
        $message = (new MakiniSchool($this->container()))->create();
        self::assertStringContainsString('Makini Driving School ready', $message);
        self::assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM schools WHERE slug = ?', [MakiniSchool::SLUG]));
        $newSchoolId = (int) $this->db->value('SELECT id FROM schools WHERE slug = ?', [MakiniSchool::SLUG]);
        self::assertSame(53, (int) $this->db->value('SELECT COUNT(*) FROM learners WHERE school_id = ?', [$newSchoolId]));
    }
}

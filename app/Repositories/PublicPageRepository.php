<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * The school's public page settings plus the read-only data the public page
 * shows: online courses, branches, the pass rate and the car count.
 */
final class PublicPageRepository extends TenantRepository
{
    /** @return array<string, mixed>|null */
    public function settings(): ?array
    {
        return $this->db->one('SELECT * FROM school_public_pages WHERE school_id = ? AND deleted_at IS NULL', [$this->schoolId()]);
    }

    /** The saved row or the defaults the page settings form starts from. @return array<string, mixed> */
    public function settingsOrDefaults(): array
    {
        return $this->settings() ?? [
            'id' => null, 'is_published' => 0, 'primary_colour' => '#1d4ed8', 'logo_path' => null,
            'tagline' => null, 'requirements_text' => null, 'about_text' => null, 'template' => 'classic',
            'accepts_applications' => 1,
            'platform_enabled' => 1,
            'whatsapp_phone' => null, 'show_pass_rate' => 0, 'show_fleet' => 0,
            'show_about' => 1, 'show_stats' => 1, 'show_branches' => 1, 'show_requirements' => 1,
        ];
    }

    /** @param array<string, mixed> $values */
    public function saveSettings(array $values): void
    {
        $existing = $this->db->one('SELECT id FROM school_public_pages WHERE school_id = ?', [$this->schoolId()]);
        if ($existing === null) {
            $this->insert('school_public_pages', ['school_id' => $this->schoolId()] + $values);
            return;
        }
        $this->updateWhere('school_public_pages', $values + ['deleted_at' => null], ['id' => (int) $existing['id']]);
    }

    /** Courses marked for the public page, in class order. @return list<array<string, mixed>> */
    public function onlineCourses(): array
    {
        return $this->db->all(
            'SELECT c.id, c.name, c.description, c.price, c.deposit, c.lessons, c.theory_hours, c.weeks, lc.code AS class_code, lc.name AS class_name
               FROM courses c JOIN licence_classes lc ON lc.id = c.licence_class_id
              WHERE c.school_id = ? AND c.deleted_at IS NULL AND c.is_active = 1 AND c.show_online = 1
              ORDER BY lc.sort_order, c.name',
            [$this->schoolId()],
        );
    }

    /** Branches marked for the public page. @return list<array<string, mixed>> */
    public function onlineBranches(): array
    {
        return $this->db->all(
            'SELECT b.id, b.name, b.town, b.phone,
                    (SELECT COUNT(*) FROM instructors i WHERE i.school_id = b.school_id AND i.branch_id = b.id AND i.deleted_at IS NULL) AS instructor_count,
                    (SELECT COUNT(*) FROM vehicles v WHERE v.school_id = b.school_id AND v.branch_id = b.id AND v.deleted_at IS NULL) AS vehicle_count
               FROM branches b
              WHERE b.school_id = ? AND b.deleted_at IS NULL AND b.is_active = 1 AND b.show_online = 1
              ORDER BY b.name',
            [$this->schoolId()],
        );
    }

    /** Active courses shown online, for the apply form's course select. @return list<array{value: int, label: string}> */
    public function onlineCourseOptions(): array
    {
        return array_map(
            static fn (array $c): array => ['value' => (int) $c['id'], 'label' => $c['name'] . ' (' . $c['class_code'] . ')'],
            $this->onlineCourses(),
        );
    }

    /** @return list<array{value: int, label: string}> */
    public function onlineBranchOptions(): array
    {
        return array_map(
            static fn (array $b): array => ['value' => (int) $b['id'], 'label' => $b['town'] === null || $b['town'] === '' ? $b['name'] : $b['name'] . ', ' . $b['town']],
            $this->onlineBranches(),
        );
    }

    /** Passed vs failed over the last 12 months. @return array{results: int, rate: int} */
    public function passRate(): array
    {
        $row = $this->db->one(
            "SELECT COUNT(*) AS results, ROUND(100 * SUM(tr.code = 'passed') / COUNT(*)) AS rate
               FROM enrolments e JOIN test_results tr ON tr.id = e.test_result_id AND tr.code IN ('passed', 'failed')
              WHERE e.school_id = ? AND e.deleted_at IS NULL AND e.updated_at >= ?",
            [$this->schoolId(), gmdate('Y-m-d H:i:s', time() - 366 * 86400)],
        );
        return ['results' => (int) ($row['results'] ?? 0), 'rate' => (int) ($row['rate'] ?? 0)];
    }

    public function fleetCount(): int
    {
        return (int) $this->db->value(
            'SELECT COUNT(*) FROM vehicles WHERE school_id = ? AND deleted_at IS NULL AND is_active = 1',
            [$this->schoolId()],
        );
    }

    /** Learners the school has ever had, for the public page's numbers strip. */
    public function learnerCount(): int
    {
        return (int) $this->db->value(
            'SELECT COUNT(*) FROM learners WHERE school_id = ? AND deleted_at IS NULL',
            [$this->schoolId()],
        );
    }

    /** Gallery photos for the public page, oldest first by display order. @return list<array<string, mixed>> */
    public function photos(): array
    {
        return $this->db->all(
            'SELECT id, file_name, caption, sort_order FROM school_public_photos WHERE school_id = ? AND deleted_at IS NULL ORDER BY sort_order, id',
            [$this->schoolId()],
        );
    }

    public function addPhoto(string $fileName, string $caption, int $sortOrder): int
    {
        return $this->insert('school_public_photos', [
            'school_id' => $this->schoolId(),
            'file_name' => $fileName,
            'caption' => $caption,
            'sort_order' => $sortOrder,
        ]);
    }

    /** @return array<string, mixed>|null */
    public function photo(int $id): ?array
    {
        return $this->db->one('SELECT id, file_name FROM school_public_photos WHERE id = ? AND school_id = ? AND deleted_at IS NULL', [$id, $this->schoolId()]);
    }

    public function deletePhoto(int $id): void
    {
        $this->updateWhere('school_public_photos', ['deleted_at' => gmdate('Y-m-d H:i:s')], ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    public function nextPhotoSort(): int
    {
        return (int) $this->db->value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM school_public_photos WHERE school_id = ? AND deleted_at IS NULL', [$this->schoolId()]);
    }
}

<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\Paginator;

final class CourseRepository extends TenantRepository
{
    public function list(string $search, ?int $classId, bool $deleted, int $page, ?string $sort = null, ?string $dir = null): Paginator
    {
        $where = 'c.school_id = ?' . ($deleted ? ' AND c.deleted_at IS NOT NULL' : ' AND c.deleted_at IS NULL');
        $params = [$this->schoolId()];
        if ($search !== '') {
            $where .= ' AND c.name LIKE ?';
            $params[] = self::like($search);
        }
        if ($classId !== null) {
            $where .= ' AND c.licence_class_id = ?';
            $params[] = $classId;
        }
        $order = self::orderBy(['name' => 'c.name', 'price' => 'c.price', 'class' => 'lc.sort_order'], $sort, $dir, 'lc.sort_order');
        return $this->paginate(
            "SELECT c.*, lc.code AS class_code, lc.name AS class_name
               FROM courses c JOIN licence_classes lc ON lc.id = c.licence_class_id
              WHERE {$where} ORDER BY {$order}, c.name",
            "SELECT COUNT(*) FROM courses c WHERE {$where}",
            $params,
            $page,
        );
    }

    /** @return array<string, mixed>|null */
    public function find(int $id, bool $withDeleted = false): ?array
    {
        return $this->db->one(
            'SELECT c.*, lc.code AS class_code, lc.name AS class_name,
                    (SELECT COUNT(*) FROM enrolments e WHERE e.school_id = c.school_id AND e.course_id = c.id AND e.deleted_at IS NULL) AS enrolment_count
               FROM courses c JOIN licence_classes lc ON lc.id = c.licence_class_id
              WHERE c.id = ? AND c.school_id = ?' . ($withDeleted ? '' : ' AND c.deleted_at IS NULL'),
            [$id, $this->schoolId()],
        );
    }

    /** @return list<array{value: int, label: string}> */
    public function options(): array
    {
        $rows = $this->db->all(
            'SELECT c.id, c.name, c.price, lc.code FROM courses c JOIN licence_classes lc ON lc.id = c.licence_class_id
              WHERE c.school_id = ? AND c.deleted_at IS NULL AND c.is_active = 1 ORDER BY lc.sort_order, c.name',
            [$this->schoolId()],
        );
        return array_map(static fn (array $r): array => [
            'value' => (int) $r['id'],
            'label' => $r['name'] . ' (' . $r['code'] . ', KES ' . number_format((float) $r['price']) . ')',
        ], $rows);
    }

    /**
     * Plan rows for a course, one per lesson type it includes.
     *
     * @return list<array<string, mixed>>
     */
    public function planFor(int $courseId): array
    {
        return $this->db->all(
            'SELECT p.lesson_type_id, p.lesson_count, p.minutes_per_lesson,
                    lt.code AS type_code, lt.name AS type_name, lt.counts_toward_course, lt.needs_vehicle, lt.needs_pdl
               FROM course_lesson_plans p
               JOIN lesson_types lt ON lt.id = p.lesson_type_id
              WHERE p.course_id = ? AND p.school_id = ? AND p.deleted_at IS NULL
              ORDER BY lt.sort_order',
            [$courseId, $this->schoolId()],
        );
    }

    /**
     * Suggested lesson counts for a licence class (platform defaults).
     *
     * @return array<int, int> lesson_type_id => count
     */
    public function classDefaults(int $licenceClassId): array
    {
        $rows = $this->db->all(
            'SELECT lesson_type_id, lesson_count FROM licence_class_lesson_defaults WHERE licence_class_id = ? AND deleted_at IS NULL',
            [$licenceClassId],
        );
        return array_map('intval', array_column($rows, 'lesson_count', 'lesson_type_id'));
    }

    /**
     * Replaces a course's plan rows and rewrites the cached courses.lessons total.
     * Soft-deleted rows are restored in place because (course_id, lesson_type_id) is unique.
     *
     * @param array<int, array{count: int, minutes: int|null}> $rows lesson_type_id => row
     */
    public function replacePlan(int $courseId, array $rows): void
    {
        $existing = $this->db->all(
            'SELECT id, lesson_type_id FROM course_lesson_plans WHERE course_id = ? AND school_id = ?',
            [$courseId, $this->schoolId()],
        );
        $byType = [];
        foreach ($existing as $row) {
            $byType[(int) $row['lesson_type_id']] = (int) $row['id'];
        }
        foreach ($rows as $typeId => $row) {
            $values = ['lesson_count' => $row['count'], 'minutes_per_lesson' => $row['minutes'], 'deleted_at' => null];
            if (isset($byType[$typeId])) {
                $this->updateWhere('course_lesson_plans', $values, ['id' => $byType[$typeId]]);
                unset($byType[$typeId]);
            } else {
                $this->insert('course_lesson_plans', [
                    'school_id' => $this->schoolId(),
                    'course_id' => $courseId,
                    'lesson_type_id' => $typeId,
                ] + $values);
            }
        }
        foreach ($byType as $rowId) {
            $this->updateWhere('course_lesson_plans', ['deleted_at' => $this->db->now()], ['id' => $rowId]);
        }
        $this->db->run(
            'UPDATE courses c SET lessons = (SELECT COALESCE(SUM(p.lesson_count), 0)
                    FROM course_lesson_plans p
                    JOIN lesson_types lt ON lt.id = p.lesson_type_id
                   WHERE p.course_id = c.id AND p.deleted_at IS NULL AND lt.counts_toward_course = 1)
             WHERE c.id = ? AND c.school_id = ?',
            [$courseId, $this->schoolId()],
        );
    }

    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        return $this->insert('courses', ['school_id' => $this->schoolId()] + $values);
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $this->updateWhere('courses', $values, ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    public function softDelete(int $id): void
    {
        $this->updateWhere('courses', ['deleted_at' => $this->db->now()], ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    public function restore(int $id): void
    {
        $this->updateWhere('courses', ['deleted_at' => null], ['id' => $id, 'school_id' => $this->schoolId()]);
    }
}

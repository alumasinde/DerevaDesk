<?php

declare(strict_types=1);

namespace App\Repositories;

/** Lessons. Every query is limited to the school; branch and instructor limits come from the service. */
final class LessonRepository extends TenantRepository
{
    private const SELECT = 'SELECT ls.*, lt.code AS type_code, lt.name AS type_name, st.code AS status_code, st.name AS status_name,
                    e.learner_id, e.course_id, c.name AS course_name, c.licence_class_id, c.lessons AS course_lessons, lc.code AS class_code,
                    l.learner_no, l.first_name, l.middle_name, l.last_name, l.phone,
                    u.id AS instructor_user_id, u.first_name AS instructor_first_name, u.middle_name AS instructor_middle_name,
                    u.last_name AS instructor_last_name, v.plate, b.name AS branch_name
               FROM lessons ls
               JOIN lesson_types lt ON lt.id = ls.lesson_type_id
               JOIN lesson_statuses st ON st.id = ls.lesson_status_id
               JOIN enrolments e ON e.id = ls.enrolment_id
               JOIN courses c ON c.id = e.course_id
               JOIN licence_classes lc ON lc.id = c.licence_class_id
               JOIN learners l ON l.id = e.learner_id
               JOIN instructors i ON i.id = ls.instructor_id
               JOIN users u ON u.id = i.user_id
               JOIN branches b ON b.id = ls.branch_id
               LEFT JOIN vehicles v ON v.id = ls.vehicle_id';

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE ls.id = ? AND ls.school_id = ? AND ls.deleted_at IS NULL', [$id, $this->schoolId()]);
    }

    /**
     * Booked or done lessons that overlap the times given. The instructor and car
     * windows already include the travel buffer; the learner window does not.
     *
     * @param array{instructor_id: int, vehicle_id: int|null, learner_id: int} $who
     * @param array{0: string, 1: string} $buffered UTC [start, end) for instructor and car
     * @param array{0: string, 1: string} $exact UTC [start, end) for the learner
     * @param list<int> $occupyingStatusIds
     * @return list<array<string, mixed>>
     */
    public function clashes(array $who, array $buffered, array $exact, array $occupyingStatusIds, ?int $exceptId): array
    {
        $statuses = implode(', ', array_fill(0, count($occupyingStatusIds), '?'));
        $vehicleSql = $who['vehicle_id'] !== null ? ' OR (ls.vehicle_id = ? AND ls.starts_at < ? AND ls.ends_at > ?)' : '';
        $params = [$this->schoolId(), ...$occupyingStatusIds, $exceptId ?? 0,
            $who['instructor_id'], $buffered[1], $buffered[0]];
        if ($who['vehicle_id'] !== null) {
            array_push($params, $who['vehicle_id'], $buffered[1], $buffered[0]);
        }
        array_push($params, $who['learner_id'], $exact[1], $exact[0]);
        return $this->db->all(
            self::SELECT . " WHERE ls.school_id = ? AND ls.deleted_at IS NULL AND ls.lesson_status_id IN ({$statuses}) AND ls.id <> ?
                AND ((ls.instructor_id = ? AND ls.starts_at < ? AND ls.ends_at > ?){$vehicleSql}
                     OR (e.learner_id = ? AND ls.starts_at < ? AND ls.ends_at > ?))
              ORDER BY ls.starts_at",
            $params,
        );
    }

    /**
     * Lessons starting in [from, to), for the diary and day views.
     *
     * @param list<int>|null $branchIds
     * @return list<array<string, mixed>>
     */
    public function between(?array $branchIds, string $fromUtc, string $toUtc, ?int $instructorId = null, ?int $branchId = null): array
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'ls.branch_id');
        $sql = self::SELECT . ' WHERE ls.school_id = ? AND ls.deleted_at IS NULL AND ls.starts_at >= ? AND ls.starts_at < ?' . $branchSql;
        $params = [$this->schoolId(), $fromUtc, $toUtc, ...$branchParams];
        if ($instructorId !== null) {
            $sql .= ' AND ls.instructor_id = ?';
            $params[] = $instructorId;
        }
        if ($branchId !== null) {
            $sql .= ' AND ls.branch_id = ?';
            $params[] = $branchId;
        }
        return $this->db->all($sql . ' ORDER BY ls.starts_at, ls.id', $params);
    }

    /** @return list<array<string, mixed>> newest first */
    public function forEnrolment(int $enrolmentId, int $limit = 50): array
    {
        return $this->db->all(
            self::SELECT . ' WHERE ls.enrolment_id = ? AND ls.school_id = ? AND ls.deleted_at IS NULL ORDER BY ls.starts_at DESC LIMIT ' . $limit,
            [$enrolmentId, $this->schoolId()],
        );
    }

    /** @return list<array<string, mixed>> */
    public function forLearner(int $learnerId, int $limit = 50): array
    {
        return $this->db->all(
            self::SELECT . ' WHERE e.learner_id = ? AND ls.school_id = ? AND ls.deleted_at IS NULL ORDER BY ls.starts_at DESC LIMIT ' . $limit,
            [$learnerId, $this->schoolId()],
        );
    }

    public function countWithStatus(int $enrolmentId, int $statusId): int
    {
        return (int) $this->db->value(
            'SELECT COUNT(*) FROM lessons WHERE enrolment_id = ? AND school_id = ? AND lesson_status_id = ? AND deleted_at IS NULL',
            [$enrolmentId, $this->schoolId(), $statusId],
        );
    }

    /**
     * Lessons of an enrolment counted per type, only in the given statuses.
     *
     * @param list<int> $statusIds
     * @return array<int, int> lesson_type_id => count
     */
    public function countByType(int $enrolmentId, array $statusIds): array
    {
        $statuses = implode(', ', array_map('intval', $statusIds));
        $rows = $this->db->all(
            "SELECT lesson_type_id, COUNT(*) AS n FROM lessons
              WHERE enrolment_id = ? AND school_id = ? AND deleted_at IS NULL AND lesson_status_id IN ({$statuses})
              GROUP BY lesson_type_id",
            [$enrolmentId, $this->schoolId()],
        );
        return array_map('intval', array_column($rows, 'n', 'lesson_type_id'));
    }

    /** Best score out of 100 from done mock tests, or null when none is done. */
    public function bestMockScore(int $enrolmentId, int $mockTypeId, int $doneStatusId): ?int
    {
        $score = $this->db->value(
            'SELECT MAX(score) FROM lessons WHERE enrolment_id = ? AND school_id = ? AND deleted_at IS NULL AND lesson_type_id = ? AND lesson_status_id = ?',
            [$enrolmentId, $this->schoolId(), $mockTypeId, $doneStatusId],
        );
        return $score === null ? null : (int) $score;
    }

    /** @return array<string, mixed>|null the next booked lesson from now */
    public function nextBooked(int $enrolmentId, int $bookedStatusId, string $nowUtc): ?array
    {
        return $this->db->one(
            self::SELECT . ' WHERE ls.enrolment_id = ? AND ls.school_id = ? AND ls.deleted_at IS NULL AND ls.lesson_status_id = ? AND ls.ends_at > ?
              ORDER BY ls.starts_at LIMIT 1',
            [$enrolmentId, $this->schoolId(), $bookedStatusId, $nowUtc],
        );
    }

    /** Booked lessons still to come for a car or an instructor ($column is vehicle_id or instructor_id). */
    public function countBookedFrom(string $column, int $id, int $bookedStatusId, string $nowUtc): int
    {
        if (!in_array($column, ['vehicle_id', 'instructor_id'], true)) {
            throw new \InvalidArgumentException($column);
        }
        return (int) $this->db->value(
            "SELECT COUNT(*) FROM lessons WHERE {$column} = ? AND school_id = ? AND lesson_status_id = ? AND ends_at > ? AND deleted_at IS NULL",
            [$id, $this->schoolId(), $bookedStatusId, $nowUtc],
        );
    }

    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        return $this->insert('lessons', ['school_id' => $this->schoolId()] + $values);
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $this->updateWhere('lessons', $values, ['id' => $id, 'school_id' => $this->schoolId()]);
    }
}

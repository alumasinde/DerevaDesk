<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Read-only figures for the dashboards and reports. Money that came in is payments with
 * status recorded or refunded (reversed ones were never real); refunds are taken off
 * on the day they were paid out. Times are UTC; callers pass UTC bounds.
 */
final class ReportRepository extends TenantRepository
{
    private const MONEY_IN = "('recorded', 'refunded')";

    /** @param list<int>|null $branchIds */
    public function paymentsIn(?array $branchIds, string $from, string $to): string
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'p.branch_id');
        return (string) $this->db->value(
            'SELECT COALESCE(SUM(p.amount), 0) FROM payments p JOIN payment_statuses ps ON ps.id = p.payment_status_id
              WHERE p.school_id = ? AND p.deleted_at IS NULL AND ps.code IN ' . self::MONEY_IN . " AND p.paid_at >= ? AND p.paid_at < ?{$branchSql}",
            [$this->schoolId(), $from, $to, ...$branchParams],
        );
    }

    /** @param list<int>|null $branchIds */
    public function refundsOut(?array $branchIds, string $from, string $to): string
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'r.branch_id');
        return (string) $this->db->value(
            "SELECT COALESCE(SUM(r.amount), 0) FROM payment_refunds r
              WHERE r.school_id = ? AND r.deleted_at IS NULL AND r.refunded_at >= ? AND r.refunded_at < ?{$branchSql}",
            [$this->schoolId(), $from, $to, ...$branchParams],
        );
    }

    /**
     * Totals per local day: money in, refunds out and new enrolments.
     *
     * @param list<int>|null $branchIds
     * @return array{in: array<string, string>, out: array<string, string>, enrolments: array<string, int>}
     */
    public function perDay(?array $branchIds, string $from, string $to, int $offsetSeconds): array
    {
        $local = static fn (string $col): string => "DATE(DATE_ADD({$col}, INTERVAL {$offsetSeconds} SECOND))";
        [$pSql, $pParams] = self::branchFilter($branchIds, 'p.branch_id');
        [$rSql, $rParams] = self::branchFilter($branchIds, 'r.branch_id');
        [$eSql, $eParams] = self::branchFilter($branchIds, 'e.branch_id');
        $in = $this->db->all(
            'SELECT ' . $local('p.paid_at') . ' AS d, SUM(p.amount) AS total FROM payments p JOIN payment_statuses ps ON ps.id = p.payment_status_id
              WHERE p.school_id = ? AND p.deleted_at IS NULL AND ps.code IN ' . self::MONEY_IN . " AND p.paid_at >= ? AND p.paid_at < ?{$pSql}
              GROUP BY " . $local('p.paid_at'),
            [$this->schoolId(), $from, $to, ...$pParams],
        );
        $out = $this->db->all(
            'SELECT ' . $local('r.refunded_at') . " AS d, SUM(r.amount) AS total FROM payment_refunds r
              WHERE r.school_id = ? AND r.deleted_at IS NULL AND r.refunded_at >= ? AND r.refunded_at < ?{$rSql}
              GROUP BY " . $local('r.refunded_at'),
            [$this->schoolId(), $from, $to, ...$rParams],
        );
        $enrolments = $this->db->all(
            'SELECT ' . $local('e.created_at') . " AS d, COUNT(*) AS n FROM enrolments e
              WHERE e.school_id = ? AND e.deleted_at IS NULL AND e.created_at >= ? AND e.created_at < ?{$eSql}
              GROUP BY " . $local('e.created_at'),
            [$this->schoolId(), $from, $to, ...$eParams],
        );
        return [
            'in' => array_map('strval', array_column($in, 'total', 'd')),
            'out' => array_map('strval', array_column($out, 'total', 'd')),
            'enrolments' => array_map('intval', array_column($enrolments, 'n', 'd')),
        ];
    }

    /**
     * Payments that came in during a period, for the daily cash report.
     *
     * @param list<int>|null $branchIds
     * @return list<array<string, mixed>>
     */
    public function payments(?array $branchIds, string $from, string $to): array
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'p.branch_id');
        return $this->db->all(
            'SELECT p.id, p.receipt_no, p.amount, p.paid_at, p.reference, p.mpesa_receipt, p.branch_id, b.name AS branch_name,
                    pm.code AS method_code, pm.name AS method_name, ps.code AS status_code,
                    l.id AS learner_id, l.learner_no, l.first_name, l.middle_name, l.last_name
               FROM payments p
               JOIN payment_statuses ps ON ps.id = p.payment_status_id
               JOIN payment_methods pm ON pm.id = p.payment_method_id
               JOIN branches b ON b.id = p.branch_id
               JOIN enrolments e ON e.id = p.enrolment_id
               JOIN learners l ON l.id = e.learner_id
              WHERE p.school_id = ? AND p.deleted_at IS NULL AND ps.code IN ' . self::MONEY_IN . " AND p.paid_at >= ? AND p.paid_at < ?{$branchSql}
              ORDER BY p.paid_at, p.id",
            [$this->schoolId(), $from, $to, ...$branchParams],
        );
    }

    /**
     * Refunds paid out during a period.
     *
     * @param list<int>|null $branchIds
     * @return list<array<string, mixed>>
     */
    public function refunds(?array $branchIds, string $from, string $to): array
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'r.branch_id');
        return $this->db->all(
            "SELECT r.id, r.amount, r.refunded_at, r.reason, r.branch_id, b.name AS branch_name, rm.name AS method_name, p.receipt_no,
                    l.id AS learner_id, l.learner_no, l.first_name, l.middle_name, l.last_name
               FROM payment_refunds r
               JOIN refund_methods rm ON rm.id = r.refund_method_id
               JOIN branches b ON b.id = r.branch_id
               JOIN payments p ON p.id = r.payment_id
               JOIN enrolments e ON e.id = r.enrolment_id
               JOIN learners l ON l.id = e.learner_id
              WHERE r.school_id = ? AND r.deleted_at IS NULL AND r.refunded_at >= ? AND r.refunded_at < ?{$branchSql}
              ORDER BY r.refunded_at, r.id",
            [$this->schoolId(), $from, $to, ...$branchParams],
        );
    }

    /**
     * Enrolments that still owe money, with what's needed to work out the overdue part.
     *
     * @param list<int>|null $branchIds
     * @return list<array<string, mixed>>
     */
    public function owing(?array $branchIds): array
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'e.branch_id');
        return $this->db->all(
            "SELECT e.id, e.branch_id, e.balance, e.price, e.discount, e.starts_on, b.name AS branch_name,
                    l.id AS learner_id, l.learner_no, l.first_name, l.middle_name, l.last_name, l.phone,
                    c.name AS course_name, es.code AS status_code,
                    ppt.code AS plan_code, pp.deposit, pp.instalment_amount, pp.instalment_count, pp.due_day,
                    (SELECT MAX(p.paid_at) FROM payments p JOIN payment_statuses ps ON ps.id = p.payment_status_id
                      WHERE p.enrolment_id = e.id AND p.deleted_at IS NULL AND ps.code IN " . self::MONEY_IN . ") AS last_paid_at
               FROM enrolments e
               JOIN enrolment_statuses es ON es.id = e.enrolment_status_id
               JOIN learners l ON l.id = e.learner_id AND l.deleted_at IS NULL
               JOIN courses c ON c.id = e.course_id
               JOIN branches b ON b.id = e.branch_id
               LEFT JOIN payment_plans pp ON pp.enrolment_id = e.id AND pp.deleted_at IS NULL
               LEFT JOIN payment_plan_types ppt ON ppt.id = pp.payment_plan_type_id
              WHERE e.school_id = ? AND e.deleted_at IS NULL AND e.balance > 0 AND es.code IN ('active', 'on_hold', 'completed'){$branchSql}
              ORDER BY e.balance DESC, e.id",
            [$this->schoolId(), ...$branchParams],
        );
    }

    /**
     * Lessons per instructor in a period, by status, with hours done.
     *
     * @param list<int>|null $branchIds
     * @return list<array<string, mixed>>
     */
    public function lessonsPerInstructor(?array $branchIds, string $from, string $to): array
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'ls.branch_id');
        return $this->db->all(
            "SELECT i.id AS instructor_id, u.first_name, u.middle_name, u.last_name, b.name AS branch_name,
                    SUM(CASE WHEN st.code = 'booked' THEN 1 ELSE 0 END) AS booked,
                    SUM(CASE WHEN st.code = 'done' THEN 1 ELSE 0 END) AS done,
                    SUM(CASE WHEN st.code = 'missed' THEN 1 ELSE 0 END) AS missed,
                    SUM(CASE WHEN st.code = 'cancelled' THEN 1 ELSE 0 END) AS cancelled,
                    SUM(CASE WHEN st.code = 'done' THEN TIMESTAMPDIFF(MINUTE, ls.starts_at, ls.ends_at) ELSE 0 END) AS minutes_done
               FROM lessons ls
               JOIN lesson_statuses st ON st.id = ls.lesson_status_id
               JOIN instructors i ON i.id = ls.instructor_id
               JOIN users u ON u.id = i.user_id
               JOIN branches b ON b.id = i.branch_id
              WHERE ls.school_id = ? AND ls.deleted_at IS NULL AND ls.starts_at >= ? AND ls.starts_at < ?{$branchSql}
              GROUP BY i.id, u.first_name, u.middle_name, u.last_name, b.name
              ORDER BY u.first_name, u.last_name, i.id",
            [$this->schoolId(), $from, $to, ...$branchParams],
        );
    }

    /**
     * Lessons per branch in a period by status (cancelled left out).
     *
     * @param list<int>|null $branchIds
     * @return array<int, array{branch_name: string, booked: int, done: int, missed: int}>
     */
    public function lessonsByBranch(?array $branchIds, string $from, string $to): array
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'ls.branch_id');
        $rows = $this->db->all(
            "SELECT ls.branch_id, b.name AS branch_name,
                    SUM(CASE WHEN st.code = 'booked' THEN 1 ELSE 0 END) AS booked,
                    SUM(CASE WHEN st.code = 'done' THEN 1 ELSE 0 END) AS done,
                    SUM(CASE WHEN st.code = 'missed' THEN 1 ELSE 0 END) AS missed
               FROM lessons ls
               JOIN lesson_statuses st ON st.id = ls.lesson_status_id
               JOIN branches b ON b.id = ls.branch_id
              WHERE ls.school_id = ? AND ls.deleted_at IS NULL AND st.code <> 'cancelled' AND ls.starts_at >= ? AND ls.starts_at < ?{$branchSql}
              GROUP BY ls.branch_id, b.name
              ORDER BY b.name",
            [$this->schoolId(), $from, $to, ...$branchParams],
        );
        $map = [];
        foreach ($rows as $r) {
            $map[(int) $r['branch_id']] = ['branch_name' => (string) $r['branch_name'], 'booked' => (int) $r['booked'], 'done' => (int) $r['done'], 'missed' => (int) $r['missed']];
        }
        return $map;
    }

    /**
     * Cars off the road.
     *
     * @param list<int>|null $branchIds
     * @return list<array<string, mixed>>
     */
    public function carsOffRoad(?array $branchIds): array
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'v.branch_id');
        return $this->db->all(
            "SELECT v.id, v.plate, b.name AS branch_name FROM vehicles v JOIN branches b ON b.id = v.branch_id
              WHERE v.school_id = ? AND v.deleted_at IS NULL AND v.is_active = 0{$branchSql} ORDER BY v.plate",
            [$this->schoolId(), ...$branchParams],
        );
    }

    /**
     * Test results per instructor, credited to the instructor of the enrolment's last done lesson.
     *
     * @param list<int>|null $branchIds
     * @return list<array<string, mixed>>
     */
    public function passRates(?array $branchIds): array
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'e.branch_id');
        return $this->db->all(
            "SELECT i.id AS instructor_id, u.first_name, u.middle_name, u.last_name,
                    SUM(CASE WHEN tr.code = 'passed' THEN 1 ELSE 0 END) AS passed,
                    SUM(CASE WHEN tr.code = 'failed' THEN 1 ELSE 0 END) AS failed
               FROM enrolments e
               JOIN test_results tr ON tr.id = e.test_result_id AND tr.code IN ('passed', 'failed')
               JOIN lessons ls ON ls.id = (
                    SELECT l2.id FROM lessons l2 JOIN lesson_statuses s2 ON s2.id = l2.lesson_status_id AND s2.code = 'done'
                     WHERE l2.enrolment_id = e.id AND l2.deleted_at IS NULL
                     ORDER BY l2.starts_at DESC, l2.id DESC LIMIT 1)
               JOIN instructors i ON i.id = ls.instructor_id
               JOIN users u ON u.id = i.user_id
              WHERE e.school_id = ? AND e.deleted_at IS NULL{$branchSql}
              GROUP BY i.id, u.first_name, u.middle_name, u.last_name
              ORDER BY u.first_name, u.last_name",
            [$this->schoolId(), ...$branchParams],
        );
    }

    /**
     * Per enrolment, lessons planned vs done for every plan row, extras taken,
     * and the last done and next booked lesson with its instructor.
     *
     * @param list<int>|null $branchIds
     * @return array{types: list<array{id: int, name: string}>, rows: list<array<string, mixed>>}
     */
    public function lessonProgress(?array $branchIds, string $nowUtc): array
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'e.branch_id');
        $rows = $this->db->all(
            "SELECT e.id AS enrolment_id, l.id AS learner_id, l.learner_no, l.first_name, l.middle_name, l.last_name,
                    c.name AS course_name, b.name AS branch_name,
                    lt.id AS lesson_type_id, lt.name AS type_name, lt.counts_toward_course, lt.sort_order AS type_order,
                    p.lesson_count AS planned,
                    (SELECT COUNT(*) FROM lessons ls JOIN lesson_statuses st ON st.id = ls.lesson_status_id
                      WHERE ls.enrolment_id = e.id AND ls.lesson_type_id = lt.id AND st.code = 'done' AND ls.deleted_at IS NULL) AS done,
                    (SELECT COUNT(*) FROM lessons ls JOIN lesson_statuses st ON st.id = ls.lesson_status_id
                      WHERE ls.enrolment_id = e.id AND ls.lesson_type_id = lt.id AND st.code <> 'cancelled' AND ls.is_extra = 1 AND ls.deleted_at IS NULL) AS extra
               FROM enrolments e
               JOIN learners l ON l.id = e.learner_id
               JOIN courses c ON c.id = e.course_id
               JOIN branches b ON b.id = e.branch_id
               JOIN course_lesson_plans p ON p.course_id = c.id AND p.deleted_at IS NULL
               JOIN lesson_types lt ON lt.id = p.lesson_type_id
              WHERE e.school_id = ? AND e.deleted_at IS NULL{$branchSql}
              ORDER BY b.name, l.last_name, l.first_name, lt.sort_order",
            [$this->schoolId(), ...$branchParams],
        );

        // Last done and next booked per enrolment, with the instructor's name.
        $dates = $this->db->all(
            "SELECT ls.enrolment_id,
                    MAX(CASE WHEN st.code = 'done' THEN ls.starts_at END) AS last_done_at,
                    MIN(CASE WHEN st.code = 'booked' AND ls.ends_at > ? THEN ls.starts_at END) AS next_at
               FROM lessons ls JOIN lesson_statuses st ON st.id = ls.lesson_status_id
              WHERE ls.school_id = ? AND ls.deleted_at IS NULL AND st.code IN ('booked', 'done')
              GROUP BY ls.enrolment_id",
            [$nowUtc, $this->schoolId()],
        );
        $byEnrolment = array_column($dates, null, 'enrolment_id');
        $instructors = $this->db->all(
            "SELECT l2.enrolment_id, l2.starts_at, CONCAT_WS(' ', iu.first_name, iu.last_name) AS instructor
               FROM lessons l2
               JOIN lesson_statuses s2 ON s2.id = l2.lesson_status_id AND s2.code = 'done'
               JOIN instructors i ON i.id = l2.instructor_id
               JOIN users iu ON iu.id = i.user_id
              WHERE l2.school_id = ? AND l2.deleted_at IS NULL",
            [$this->schoolId()],
        );
        $lastInstructor = [];
        foreach ($instructors as $r) {
            $key = (int) $r['enrolment_id'];
            if (!isset($lastInstructor[$key]) || $r['starts_at'] > $lastInstructor[$key]['starts_at']) {
                $lastInstructor[$key] = $r;
            }
        }

        $types = [];
        $byEnrolmentRows = [];
        foreach ($rows as $r) {
            $id = (int) $r['enrolment_id'];
            $typeId = (int) $r['lesson_type_id'];
            if (!isset($types[$typeId])) {
                $types[$typeId] = ['id' => $typeId, 'name' => (string) $r['type_name'], 'order' => (int) $r['type_order']];
            }
            if (!isset($byEnrolmentRows[$id])) {
                $byEnrolmentRows[$id] = $r + ['types' => [], 'last_done_at' => $byEnrolment[$id]['last_done_at'] ?? null, 'next_at' => $byEnrolment[$id]['next_at'] ?? null, 'last_instructor' => $lastInstructor[$id]['instructor'] ?? null];
            }
            $byEnrolmentRows[$id]['types'][$typeId] = ['planned' => (int) $r['planned'], 'done' => (int) $r['done'], 'extra' => (int) $r['extra'], 'counts' => (int) $r['counts_toward_course'] === 1];
            $byEnrolmentRows[$id]['extra_total'] = ($byEnrolmentRows[$id]['extra_total'] ?? 0) + (int) $r['extra'];
        }
        usort($types, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);
        return ['types' => array_values($types), 'rows' => array_values($byEnrolmentRows)];
    }

    /**
     * Money in, refunds out and balances owed per branch, for the branch table.
     *
     * @param list<int>|null $branchIds
     * @return array{in: array<int, string>, out: array<int, string>, owed: array<int, string>}
     */
    public function moneyByBranch(?array $branchIds, string $from, string $to): array
    {
        [$pSql, $pParams] = self::branchFilter($branchIds, 'p.branch_id');
        [$rSql, $rParams] = self::branchFilter($branchIds, 'r.branch_id');
        [$eSql, $eParams] = self::branchFilter($branchIds, 'e.branch_id');
        $in = $this->db->all(
            'SELECT p.branch_id, SUM(p.amount) AS total FROM payments p JOIN payment_statuses ps ON ps.id = p.payment_status_id
              WHERE p.school_id = ? AND p.deleted_at IS NULL AND ps.code IN ' . self::MONEY_IN . " AND p.paid_at >= ? AND p.paid_at < ?{$pSql}
              GROUP BY p.branch_id",
            [$this->schoolId(), $from, $to, ...$pParams],
        );
        $out = $this->db->all(
            "SELECT r.branch_id, SUM(r.amount) AS total FROM payment_refunds r
              WHERE r.school_id = ? AND r.deleted_at IS NULL AND r.refunded_at >= ? AND r.refunded_at < ?{$rSql}
              GROUP BY r.branch_id",
            [$this->schoolId(), $from, $to, ...$rParams],
        );
        $owed = $this->db->all(
            "SELECT e.branch_id, SUM(e.balance) AS total FROM enrolments e JOIN enrolment_statuses s ON s.id = e.enrolment_status_id
              WHERE e.school_id = ? AND e.deleted_at IS NULL AND e.balance > 0 AND s.code IN ('active', 'on_hold', 'completed'){$eSql}
              GROUP BY e.branch_id",
            [$this->schoolId(), ...$eParams],
        );
        return [
            'in' => array_map('strval', array_column($in, 'total', 'branch_id')),
            'out' => array_map('strval', array_column($out, 'total', 'branch_id')),
            'owed' => array_map('strval', array_column($owed, 'total', 'branch_id')),
        ];
    }
}

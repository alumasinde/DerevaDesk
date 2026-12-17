<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\BranchRepository;
use App\Repositories\InstructorRepository;
use App\Repositories\LessonRepository;
use App\Repositories\VehicleRepository;
use App\Support\LocalTime;
use App\Support\PersonName;

/**
 * One day's lessons, a column per instructor or per car, half-hour rows from
 * 06:00 to 20:00. See docs/12-lessons-and-fleet.md.
 */
final class DiaryController
{
    public const FIRST_HOUR = 6;
    public const LAST_HOUR = 20;
    /** Pixels for one minute: a half-hour row is 48px. */
    private const PX_PER_MINUTE = 1.6;

    public function __construct(
        private readonly Page $page,
        private readonly Auth $auth,
        private readonly BranchRepository $branches,
        private readonly InstructorRepository $instructors,
        private readonly VehicleRepository $vehicles,
        private readonly LessonRepository $lessons,
        private readonly LocalTime $time,
    ) {
    }

    public function show(Request $request): Response
    {
        $date = $request->string('date');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
            $date = $this->time->today();
        }
        $view = $request->string('view') === 'car' ? 'car' : 'instructor';

        $scope = $this->auth->coversAllBranches('diary.view_all_branches') ? null : $this->auth->branchScope('diary.view_branch');
        $branchOptions = $this->branches->options($scope);
        $branchIds = array_column($branchOptions, 'value');
        $branch = $request->string('branch');
        $branchId = ctype_digit($branch) && in_array((int) $branch, $branchIds, true) ? (int) $branch : null;
        if ($branchId === null && count($branchIds) === 1) {
            $branchId = $branchIds[0];
        }
        $columnScope = $branchId !== null ? [$branchId] : $scope;

        [$from, $to] = $this->time->dayRangeUtc($date, $date);
        $rows = array_values(array_filter(
            $this->lessons->between($scope, $from, $to, null, $branchId),
            static fn (array $l): bool => $l['status_code'] !== 'cancelled',
        ));

        $columns = [];
        if ($view === 'instructor') {
            foreach ($this->instructors->forBranches($columnScope, true) as $i) {
                $columns[(string) $i['id']] = ['key' => (int) $i['id'], 'label' => PersonName::shortFromRow($i), 'sub' => (string) $i['class_codes'], 'lessons' => []];
            }
        } else {
            foreach ($this->vehicles->forBranches($columnScope, true) as $v) {
                $columns[(string) $v['id']] = ['key' => (int) $v['id'], 'label' => (string) $v['plate'], 'sub' => $v['class_code'] . ($v['make_model'] ? ' · ' . $v['make_model'] : ''), 'lessons' => []];
            }
        }
        foreach ($rows as $lesson) {
            $key = (string) ($view === 'instructor' ? $lesson['instructor_id'] : ($lesson['vehicle_id'] ?? 'none'));
            if (!isset($columns[$key])) {
                // A deactivated instructor or a car off the road still shows its lessons.
                $columns[$key] = [
                    'key' => $key === 'none' ? null : (int) $key,
                    'label' => $view === 'instructor' ? PersonName::shortFromRow($lesson, 'instructor_') : ($lesson['plate'] ?? 'No car'),
                    'sub' => $key === 'none' ? 'Theory' : 'Not bookable now',
                    'lessons' => [],
                ];
            }
            $columns[$key]['lessons'][] = $lesson + $this->position($lesson);
        }

        $times = [];
        for ($m = self::FIRST_HOUR * 60; $m < self::LAST_HOUR * 60; $m += 30) {
            $times[] = sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
        }

        // A "now" marker on today's grid, placed like a lesson block.
        $nowTop = null;
        $nowTime = null;
        if ($date === $this->time->today()) {
            $nowTime = $this->time->fromUtc($this->time->nowUtc(), 'H:i');
            $mins = self::minutes($nowTime) - self::FIRST_HOUR * 60;
            if ($mins >= 0 && $mins <= (self::LAST_HOUR - self::FIRST_HOUR) * 60) {
                $nowTop = (int) round($mins * self::PX_PER_MINUTE);
            }
        }

        return $this->page->render('diary/show.twig', [
            'date' => $date,
            'prev' => LocalTime::addDays($date, -1),
            'next' => LocalTime::addDays($date, 1),
            'today' => $this->time->today(),
            'view' => $view,
            'branchOptions' => $branchOptions,
            'branchId' => $branchId,
            'columns' => array_values($columns),
            'times' => $times,
            'nowTop' => $nowTop,
            'nowTime' => $nowTime,
            'count' => count($rows),
            'canBook' => $this->auth->can('lessons.book'),
            'canMove' => $this->auth->can('lessons.reschedule'),
            'nav' => 'diary',
        ], ['diary-grid' => 'diary/_grid.twig']);
    }

    /**
     * Where a lesson sits in the grid, clipped to the hours shown.
     *
     * @param array<string, mixed> $lesson
     * @return array{top: int, height: int, from: string, to: string}
     */
    private function position(array $lesson): array
    {
        $from = $this->time->fromUtc((string) $lesson['starts_at'], 'H:i');
        $to = $this->time->fromUtc((string) $lesson['ends_at'], 'H:i');
        $startDay = $this->time->fromUtc((string) $lesson['starts_at'], 'Y-m-d');
        $endDay = $this->time->fromUtc((string) $lesson['ends_at'], 'Y-m-d');
        $start = self::minutes($from) - self::FIRST_HOUR * 60;
        $end = $endDay > $startDay ? 24 * 60 : self::minutes($to);
        $end -= self::FIRST_HOUR * 60;
        $span = (self::LAST_HOUR - self::FIRST_HOUR) * 60;
        $start = max(0, min($span - 15, $start));
        $end = max($start + 15, min($span, $end));
        return [
            'top' => (int) round($start * self::PX_PER_MINUTE),
            'height' => (int) round(($end - $start) * self::PX_PER_MINUTE),
            'from' => $from,
            'to' => $to,
        ];
    }

    private static function minutes(string $hhmm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));
        return $h * 60 + $m;
    }
}

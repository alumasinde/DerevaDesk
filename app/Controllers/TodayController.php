<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\InstructorRepository;
use App\Repositories\LessonRepository;
use App\Support\LocalTime;

/** The instructor's phone view: today's lessons, next first, and the coming week. */
final class TodayController
{
    public function __construct(
        private readonly Page $page,
        private readonly Auth $auth,
        private readonly InstructorRepository $instructors,
        private readonly LessonRepository $lessons,
        private readonly LocalTime $time,
    ) {
    }

    public function show(Request $request): Response
    {
        $instructor = $this->auth->id() === null ? null : $this->instructors->findByUser((int) $this->auth->id());
        $today = $this->time->today();
        $data = ['instructor' => $instructor, 'today' => $today, 'lessons' => [], 'week' => [], 'nextId' => null, 'nav' => 'today'];
        if ($instructor === null || $instructor['deleted_at'] !== null) {
            $data['instructor'] = null;
            return $this->page->render('today/show.twig', $data);
        }

        [$from, $to] = $this->time->dayRangeUtc($today, $today);
        $now = $this->time->nowUtc();
        $rows = array_values(array_filter(
            $this->lessons->between(null, $from, $to, (int) $instructor['id']),
            static fn (array $l): bool => $l['status_code'] !== 'cancelled',
        ));
        foreach ($rows as $row) {
            if ($row['status_code'] === 'booked' && $row['ends_at'] > $now) {
                $data['nextId'] = (int) $row['id'];
                break;
            }
        }
        // Lessons still to do first (next on top), then the ones already closed.
        usort($rows, static function (array $a, array $b) use ($now): int {
            $aOpen = $a['status_code'] === 'booked' && $a['ends_at'] > $now ? 0 : 1;
            $bOpen = $b['status_code'] === 'booked' && $b['ends_at'] > $now ? 0 : 1;
            return [$aOpen, $a['starts_at']] <=> [$bOpen, $b['starts_at']];
        });
        $data['lessons'] = array_map(fn (array $l): array => $l + ['started' => $l['starts_at'] <= $now], $rows);

        [$weekFrom, $weekTo] = $this->time->dayRangeUtc(LocalTime::addDays($today, 1), LocalTime::addDays($today, 7));
        foreach ($this->lessons->between(null, $weekFrom, $weekTo, (int) $instructor['id']) as $l) {
            if ($l['status_code'] === 'booked') {
                $data['week'][$this->time->fromUtc((string) $l['starts_at'], 'Y-m-d')][] = $l;
            }
        }
        return $this->page->render('today/show.twig', $data);
    }
}

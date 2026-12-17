<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Repositories\EnrolmentRepository;
use App\Repositories\InstructorRepository;
use App\Repositories\LookupRepository;
use App\Repositories\VehicleRepository;
use App\Services\LessonService;
use App\Support\LocalTime;
use App\Support\PersonName;

/** Booking, moving and closing lessons. See docs/12-lessons-and-fleet.md. */
final class LessonController
{
    public function __construct(
        private readonly Page $page,
        private readonly Auth $auth,
        private readonly LessonService $service,
        private readonly EnrolmentRepository $enrolments,
        private readonly InstructorRepository $instructors,
        private readonly VehicleRepository $vehicles,
        private readonly LookupRepository $lookups,
        private readonly LocalTime $time,
    ) {
    }

    /** An active enrolment the user may book for, or null. @return array<string, mixed>|null */
    private function bookableEnrolment(int $id): ?array
    {
        $enrolment = $id > 0 ? $this->enrolments->find($id) : null;
        if ($enrolment === null || !$this->auth->canInBranch('lessons.book', (int) $enrolment['branch_id'])) {
            return null;
        }
        return $enrolment;
    }

    /**
     * Instructor and car options for a branch scope. Each label carries what the
     * booker needs to choose: classes for instructors, class for cars.
     *
     * @param list<int>|null $branchIds
     * @return array{instructorOptions: list<array{value: int, label: string}>, vehicleOptions: list<array{value: int, label: string}>}
     */
    private function resourceOptions(?array $branchIds): array
    {
        $instructors = array_map(static fn (array $i): array => [
            'value' => (int) $i['id'],
            'label' => PersonName::fromRow($i) . ($i['class_codes'] ? ' (' . $i['class_codes'] . ')' : ''),
        ], $this->instructors->forBranches($branchIds, true));
        $vehicles = array_map(static fn (array $v): array => [
            'value' => (int) $v['id'],
            'label' => $v['plate'] . ' · ' . $v['class_code'] . ($v['make_model'] ? ' · ' . $v['make_model'] : ''),
        ], $this->vehicles->forBranches($branchIds, true));
        return ['instructorOptions' => $instructors, 'vehicleOptions' => $vehicles];
    }

    /** @return array<string, mixed> */
    private function bookingData(Request $request, ?array $enrolment): array
    {
        $scope = $enrolment !== null ? [(int) $enrolment['branch_id']] : $this->auth->branchScope('lessons.book');
        return [
            'enrolment' => $enrolment,
            'results' => $enrolment === null ? $this->enrolments->searchActive($this->auth->branchScope('lessons.book'), $request->string('q')) : [],
            'typeOptions' => $this->lookups->options('lesson_types'),
            'typeCodes' => array_column($this->lookups->all('lesson_types'), 'code', 'id'),
            'defaults' => [
                'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $request->string('date')) ? $request->string('date') : $this->time->today(),
                'start_time' => preg_match('/^\d{2}:\d{2}$/', $request->string('time')) ? $request->string('time') : '',
                'minutes' => '60',
                'instructor_id' => $request->string('instructor'),
                'vehicle_id' => $request->string('vehicle'),
                'lesson_type_id' => (string) $this->lookups->idFor('lesson_types', 'practical'),
            ],
            'canOverride' => $this->auth->can('lessons.override_clash'),
            'canOverridePdl' => $this->auth->can('lessons.override_pdl'),
            'nav' => 'diary',
        ] + $this->resourceOptions($scope);
    }

    public function create(Request $request): Response
    {
        $enrolment = $this->bookableEnrolment($request->int('enrolment'));
        return $this->page->render('lessons/form.twig', $this->bookingData($request, $enrolment), ['enrolment-results' => 'lessons/_enrolment_results.twig']);
    }

    public function store(Request $request): Response
    {
        try {
            $id = $this->service->book($request->body);
        } catch (ValidationException $e) {
            $enrolment = $this->bookableEnrolment((int) $request->string('enrolment_id'));
            return $this->page->invalid($request, 'lessons/form.twig', $this->bookingData($request, $enrolment), $e);
        }
        $warnings = $this->service->bookingWarnings();
        return $this->page->redirect($request, 'lessons.show', ['id' => $id], $warnings === [] ? 'Lesson booked.' : 'Lesson booked. ' . implode(' ', $warnings));
    }

    /** @return array<string, mixed> */
    private function showData(array $lesson): array
    {
        $booked = $lesson['status_code'] === 'booked';
        $started = strtotime($lesson['starts_at'] . ' UTC') <= time();
        $branch = (int) $lesson['branch_id'];
        return [
            'lesson' => $lesson,
            'own' => $this->service->isOwn($lesson),
            'may' => [
                'complete' => $booked && $started && $this->service->may('lessons.complete', $lesson),
                'note' => $lesson['status_code'] !== 'cancelled' && $this->service->may('lessons.update', $lesson),
                'update' => $this->auth->canInBranch('lessons.update', $branch),
                'move' => $booked && $this->auth->canInBranch('lessons.reschedule', $branch),
                'missed' => $booked && $this->auth->canInBranch('lessons.mark_missed', $branch),
                'cancel' => $booked && $this->auth->canInBranch('lessons.cancel', $branch),
                'learner' => $this->auth->canInBranch('learners.view', $branch),
            ],
            'nav' => $this->auth->can('lessons.view') ? 'diary' : 'today',
        ];
    }

    public function show(Request $request): Response
    {
        return $this->page->render('lessons/show.twig', $this->showData($this->service->find($request->routeInt('id'))));
    }

    /** @return array<string, mixed> */
    private function moveData(array $lesson): array
    {
        return [
            'lesson' => $lesson,
            'current' => [
                'date' => $this->time->fromUtc((string) $lesson['starts_at'], 'Y-m-d'),
                'start_time' => $this->time->fromUtc((string) $lesson['starts_at'], 'H:i'),
                'minutes' => (string) (int) round((strtotime((string) $lesson['ends_at']) - strtotime((string) $lesson['starts_at'])) / 60),
                'instructor_id' => (string) $lesson['instructor_id'],
                'vehicle_id' => (string) ($lesson['vehicle_id'] ?? ''),
            ],
            'needsCar' => $lesson['type_code'] !== 'theory',
            'canOverride' => $this->auth->canInBranch('lessons.override_clash', (int) $lesson['branch_id']),
            'canOverridePdl' => $this->auth->canInBranch('lessons.override_pdl', (int) $lesson['branch_id']),
            'nav' => 'diary',
        ] + $this->resourceOptions([(int) $lesson['branch_id']]);
    }

    public function moveForm(Request $request): Response
    {
        $lesson = $this->service->find($request->routeInt('id'));
        $this->auth->requireInBranch('lessons.reschedule', (int) $lesson['branch_id']);
        return $this->page->render('lessons/move.twig', $this->moveData($lesson));
    }

    public function move(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->reschedule($id, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'lessons/move.twig', $this->moveData($this->service->find($id)), $e);
        }
        return $this->page->redirect($request, 'lessons.show', ['id' => $id], 'Lesson moved.');
    }

    /** Diary drag and drop. Answers 204 with a toast; the diary reloads its grid itself. */
    public function drop(Request $request): Response
    {
        $id = $request->routeInt('id');
        $instructor = $request->string('instructor_id');
        $vehicle = $request->string('vehicle_id');
        try {
            $this->service->move($id, $request->string('starts_at'), ctype_digit($instructor) ? (int) $instructor : null, ctype_digit($vehicle) ? (int) $vehicle : null);
        } catch (ValidationException $e) {
            return Response::json(['message' => $e->getMessage()], 422);
        }
        return Response::json(['message' => 'Lesson moved.']);
    }

    public function update(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->update($id, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'lessons/show.twig', $this->showData($this->service->find($id)), $e);
        }
        return $this->page->redirect($request, 'lessons.show', ['id' => $id], 'Lesson saved.');
    }

    public function complete(Request $request): Response
    {
        $id = $request->routeInt('id');
        $note = $request->string('note');
        try {
            $this->service->complete($id, $note === '' ? null : $note, $request->string('score'));
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'lessons/show.twig', $this->showData($this->service->find($id)), $e);
        }
        return $this->back($request, $id, 'Marked done.');
    }

    public function note(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->addNote($id, $request->string('note'));
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'lessons/show.twig', $this->showData($this->service->find($id)), $e);
        }
        return $this->back($request, $id, 'Note saved.');
    }

    public function missed(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->markMissed($id);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'lessons/show.twig', $this->showData($this->service->find($id)), $e);
        }
        return $this->page->redirect($request, 'lessons.show', ['id' => $id], 'Marked missed.');
    }

    public function cancel(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->cancel($id);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'lessons/show.twig', $this->showData($this->service->find($id)), $e);
        }
        return $this->page->redirect($request, 'lessons.show', ['id' => $id], 'Lesson cancelled.');
    }

    /** After done or a note: back to the instructor's day when they came from it. */
    private function back(Request $request, int $id, string $message): Response
    {
        if ($request->string('return') === 'today') {
            return $this->page->redirect($request, 'today', [], $message);
        }
        return $this->page->redirect($request, 'lessons.show', ['id' => $id], $message);
    }
}

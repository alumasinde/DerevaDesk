<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Repositories\CourseRepository;
use App\Repositories\EnrolmentRepository;
use App\Repositories\LookupRepository;
use App\Services\CourseService;

final class CourseController
{
    public function __construct(
        private readonly Page $page,
        private readonly Auth $auth,
        private readonly CourseRepository $courses,
        private readonly EnrolmentRepository $enrolments,
        private readonly LookupRepository $lookups,
        private readonly CourseService $service,
    ) {
    }

    public function index(Request $request): Response
    {
        $class = $request->string('class');
        $deleted = $request->string('status') === 'deleted' && $this->auth->can('courses.restore');
        $list = $this->courses->list($request->string('q'), ctype_digit($class) ? (int) $class : null, $deleted, $request->int('page', 1), $request->string('sort') ?: null, $request->string('dir') ?: null);
        return $this->page->render('courses/index.twig', [
            'page' => $list,
            'classOptions' => $this->lookups->options('licence_classes'),
            'nav' => 'courses',
        ], ['results' => 'courses/_table.twig']);
    }

    /** @return array<string, mixed> */
    private function formData(?array $course): array
    {
        $plan = [];
        $planTotal = 0;
        if ($course !== null) {
            foreach ($this->courses->planFor((int) $course['id']) as $row) {
                $plan[(int) $row['lesson_type_id']] = [
                    'count' => (int) $row['lesson_count'],
                    'minutes' => $row['minutes_per_lesson'] === null ? null : (int) $row['minutes_per_lesson'],
                ];
                if ((int) $row['counts_toward_course'] === 1) {
                    $planTotal += (int) $row['lesson_count'];
                }
            }
        }
        return [
            'course' => $course,
            'classOptions' => $this->lookups->options('licence_classes'),
            'lessonTypes' => $this->activeLessonTypes(),
            'plan' => $plan,
            'planTotal' => $planTotal,
            'nav' => 'courses',
        ];
    }

    /** @return list<array<string, mixed>> */
    private function activeLessonTypes(): array
    {
        return array_values(array_filter(
            $this->lookups->all('lesson_types'),
            static fn (array $t): bool => (int) $t['is_active'] === 1,
        ));
    }

    /** @param array<int, array{count: int, minutes: int|null}> $plan */
    private function planTotal(array $plan): int
    {
        $total = 0;
        foreach ($plan as $typeId => $row) {
            $type = $this->lookups->find('lesson_types', (int) $typeId);
            if ($type !== null && (int) $type['counts_toward_course'] === 1) {
                $total += (int) $row['count'];
            }
        }
        return $total;
    }

    /** The lesson-plan fields prefilled with a class's defaults (course form). */
    public function planFields(Request $request): Response
    {
        $plan = [];
        foreach ($this->courses->classDefaults($request->int('licence_class_id')) as $typeId => $count) {
            $plan[$typeId] = ['count' => $count, 'minutes' => null];
        }
        return $this->page->render('courses/form.twig', [
            'course' => null,
            'lessonTypes' => $this->activeLessonTypes(),
            'plan' => $plan,
            'planTotal' => $this->planTotal($plan),
        ], ['plan-fields' => 'courses/_plan_fields.twig']);
    }

    public function show(Request $request): Response
    {
        $course = $this->service->find($request->routeInt('id'), $this->auth->can('courses.restore'));
        $learners = $this->auth->can('enrolments.view') ? $this->enrolments->forCourse((int) $course['id']) : [];
        return $this->page->render('courses/show.twig', ['course' => $course, 'plan' => $this->courses->planFor((int) $course['id']), 'enrolments' => $learners, 'nav' => 'courses']);
    }

    public function create(Request $request): Response
    {
        return $this->page->render('courses/form.twig', $this->formData(null));
    }

    public function store(Request $request): Response
    {
        try {
            $this->service->create($request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'courses/form.twig', $this->formData(null), $e);
        }
        return $this->page->redirect($request, 'courses.index', [], 'Course added.');
    }

    public function edit(Request $request): Response
    {
        return $this->page->render('courses/form.twig', $this->formData($this->service->find($request->routeInt('id'))));
    }

    public function update(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->update($id, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'courses/form.twig', $this->formData($this->service->find($id)), $e);
        }
        return $this->page->redirect($request, 'courses.index', [], 'Course saved.');
    }

    public function delete(Request $request): Response
    {
        $this->service->delete($request->routeInt('id'));
        return $this->page->redirect($request, 'courses.index', [], 'Course deleted. Current enrolments keep their price.');
    }

    public function restore(Request $request): Response
    {
        $this->service->restore($request->routeInt('id'));
        return $this->page->redirect($request, 'courses.index', [], 'Course restored.');
    }
}

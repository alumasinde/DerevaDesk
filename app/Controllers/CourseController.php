<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Repositories\CourseRepository;
use App\Repositories\LookupRepository;
use App\Services\CourseService;

final class CourseController
{
    public function __construct(
        private readonly Page $page,
        private readonly Auth $auth,
        private readonly CourseRepository $courses,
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
        return ['course' => $course, 'classOptions' => $this->lookups->options('licence_classes'), 'nav' => 'courses'];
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

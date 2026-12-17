<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Repositories\BranchRepository;
use App\Repositories\InstructorRepository;
use App\Repositories\LookupRepository;
use App\Services\InstructorService;

final class InstructorController
{
    public function __construct(
        private readonly Page $page,
        private readonly Auth $auth,
        private readonly InstructorRepository $instructors,
        private readonly BranchRepository $branches,
        private readonly LookupRepository $lookups,
        private readonly InstructorService $service,
    ) {
    }

    public function index(Request $request): Response
    {
        $scope = $this->auth->branchScope('instructors.view');
        $branch = $request->string('branch');
        $status = $request->string('status');
        if ($status === 'deleted' && !$this->auth->can('instructors.restore')) {
            $status = '';
        }
        $list = $this->instructors->list($scope, $request->string('q'), ctype_digit($branch) ? (int) $branch : null, $status, $request->int('page', 1), $request->string('sort') ?: null, $request->string('dir') ?: null);
        return $this->page->render('instructors/index.twig', [
            'page' => $list,
            'branchOptions' => $this->branches->options($scope),
            'nav' => 'instructors',
        ], ['results' => 'instructors/_table.twig']);
    }

    /** @return array<string, mixed> */
    private function formData(?array $instructor, string $permission): array
    {
        return [
            'instructor' => $instructor,
            'classIds' => $instructor === null ? [] : $this->instructors->classIds((int) $instructor['id']),
            'staffOptions' => $instructor === null ? $this->instructors->staffOptions() : [],
            'branchOptions' => $this->branches->options($this->auth->branchScope($permission)),
            'classes' => $this->lookups->options('licence_classes'),
            'nav' => 'instructors',
        ];
    }

    public function show(Request $request): Response
    {
        $instructor = $this->service->find($request->routeInt('id'), 'instructors.view', $this->auth->can('instructors.restore'));
        return $this->page->render('instructors/show.twig', ['instructor' => $instructor, 'nav' => 'instructors']);
    }

    public function create(Request $request): Response
    {
        return $this->page->render('instructors/form.twig', $this->formData(null, 'instructors.create'));
    }

    public function store(Request $request): Response
    {
        try {
            $this->service->create($request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'instructors/form.twig', $this->formData(null, 'instructors.create'), $e);
        }
        return $this->page->redirect($request, 'instructors.index', [], 'Instructor added.');
    }

    public function edit(Request $request): Response
    {
        return $this->page->render('instructors/form.twig', $this->formData($this->service->find($request->routeInt('id'), 'instructors.update'), 'instructors.update'));
    }

    public function update(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->update($id, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'instructors/form.twig', $this->formData($this->service->find($id, 'instructors.update'), 'instructors.update'), $e);
        }
        return $this->page->redirect($request, 'instructors.index', [], 'Instructor saved.');
    }

    public function setActive(Request $request): Response
    {
        $active = $request->string('active') === '1';
        $this->service->setActive($request->routeInt('id'), $active);
        return $this->page->redirect($request, 'instructors.index', [], $active ? 'Instructor active again.' : 'Instructor deactivated. They can no longer be booked.');
    }

    public function delete(Request $request): Response
    {
        try {
            $this->service->delete($request->routeInt('id'));
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'instructors.index', [], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'instructors.index', [], 'Instructor deleted. You can restore them from deleted instructors.');
    }

    public function restore(Request $request): Response
    {
        try {
            $this->service->restore($request->routeInt('id'));
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'instructors.index', ['status' => 'deleted'], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'instructors.index', [], 'Instructor restored.');
    }
}

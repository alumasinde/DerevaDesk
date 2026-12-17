<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Repositories\BranchRepository;
use App\Services\BranchService;

final class BranchController
{
    public function __construct(
        private readonly Page $page,
        private readonly Auth $auth,
        private readonly BranchRepository $branches,
        private readonly BranchService $service,
    ) {
    }

    public function index(Request $request): Response
    {
        $deleted = $request->string('status') === 'deleted' && $this->auth->can('branches.restore');
        $list = $this->branches->list($this->auth->branchScope('branches.view'), $request->string('q'), $deleted, $request->int('page', 1));
        return $this->page->render('branches/index.twig', ['page' => $list, 'nav' => 'branches'], ['results' => 'branches/_table.twig']);
    }

    public function show(Request $request): Response
    {
        $branch = $this->service->find($request->routeInt('id'), 'branches.view', $this->auth->can('branches.restore'));
        return $this->page->render('branches/show.twig', ['branch' => $branch, 'nav' => 'branches']);
    }

    public function create(Request $request): Response
    {
        return $this->page->render('branches/form.twig', ['branch' => null, 'nav' => 'branches']);
    }

    public function store(Request $request): Response
    {
        try {
            $this->service->create($request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'branches/form.twig', ['branch' => null, 'nav' => 'branches'], $e);
        }
        return $this->page->redirect($request, 'branches.index', [], 'Branch added.');
    }

    public function edit(Request $request): Response
    {
        return $this->page->render('branches/form.twig', ['branch' => $this->service->find($request->routeInt('id'), 'branches.update'), 'nav' => 'branches']);
    }

    public function update(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->update($id, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'branches/form.twig', ['branch' => $this->service->find($id, 'branches.update'), 'nav' => 'branches'], $e);
        }
        return $this->page->redirect($request, 'branches.index', [], 'Branch saved.');
    }

    public function delete(Request $request): Response
    {
        try {
            $this->service->delete($request->routeInt('id'));
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'branches.index', [], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'branches.index', [], 'Branch deleted. You can restore it from deleted branches.');
    }

    public function restore(Request $request): Response
    {
        $this->service->restore($request->routeInt('id'));
        return $this->page->redirect($request, 'branches.index', [], 'Branch restored.');
    }
}

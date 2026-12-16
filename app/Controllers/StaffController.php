<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Repositories\BranchRepository;
use App\Repositories\RoleRepository;
use App\Repositories\UserRepository;
use App\Services\StaffService;

final class StaffController
{
    public function __construct(
        private readonly Page $page,
        private readonly Auth $auth,
        private readonly UserRepository $users,
        private readonly RoleRepository $roles,
        private readonly BranchRepository $branches,
        private readonly StaffService $service,
    ) {
    }

    public function index(Request $request): Response
    {
        $status = $request->string('status');
        if ($status === 'deleted' && !$this->auth->can('staff.restore')) {
            $status = '';
        }
        $list = $this->users->list($this->auth->branchScope('staff.view'), $request->string('q'), $status, $request->int('page', 1), $request->string('sort') ?: null, $request->string('dir') ?: null);
        return $this->page->render('staff/index.twig', ['page' => $list, 'nav' => 'staff'], ['results' => 'staff/_table.twig']);
    }

    /** @return array<string, mixed> */
    private function formData(): array
    {
        return [
            'roleOptions' => array_map(static fn (array $r): array => ['value' => (int) $r['id'], 'label' => (string) $r['name']], $this->roles->list()),
            'branchOptions' => [
                ...($this->auth->coversAllBranches('roles.assign') ? [['value' => 'all', 'label' => 'All branches']] : []),
                ...$this->branches->options($this->auth->branchScope('roles.assign')),
            ],
            'allBranches' => $this->auth->coversAllBranches('roles.assign'),
            'nav' => 'staff',
        ];
    }

    public function create(Request $request): Response
    {
        return $this->page->render('staff/form.twig', ['member' => null] + $this->formData());
    }

    public function store(Request $request): Response
    {
        try {
            $id = $this->service->create($request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'staff/form.twig', ['member' => null] + $this->formData(), $e);
        }
        return $this->page->redirect($request, 'staff.show', ['id' => $id], 'Staff member added. Give them their temporary password; they will change it when they first log in.');
    }

    public function show(Request $request): Response
    {
        $member = $this->service->find($request->routeInt('id'), $this->auth->can('staff.restore'));
        return $this->page->render('staff/show.twig', ['member' => $member, 'assignments' => $this->roles->assignments((int) $member['id'])] + $this->formData());
    }

    public function edit(Request $request): Response
    {
        return $this->page->render('staff/form.twig', ['member' => $this->service->find($request->routeInt('id'))] + $this->formData());
    }

    public function update(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->update($id, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'staff/form.twig', ['member' => $this->service->find($id)] + $this->formData(), $e);
        }
        return $this->page->redirect($request, 'staff.show', ['id' => $id], 'Details saved.');
    }

    public function setActive(Request $request): Response
    {
        $id = $request->routeInt('id');
        $active = $request->string('active') === '1';
        try {
            $this->service->setActive($id, $active);
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'staff.show', ['id' => $id], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'staff.show', ['id' => $id], $active ? 'Account switched on.' : 'Account switched off. They can no longer log in.');
    }

    public function delete(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->delete($id);
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'staff.show', ['id' => $id], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'staff.index', [], 'Staff member deleted.');
    }

    public function restore(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->restore($id);
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'staff.index', ['status' => 'deleted'], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'staff.show', ['id' => $id], 'Staff member restored.');
    }

    public function editPassword(Request $request): Response
    {
        return $this->page->render('staff/password.twig', ['member' => $this->service->find($request->routeInt('id')), 'nav' => 'staff']);
    }

    public function resetPassword(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->resetPassword($id, (string) $request->input('password', ''), (string) $request->input('password_confirmation', ''));
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'staff/password.twig', ['member' => $this->service->find($id), 'nav' => 'staff'], $e);
        }
        return $this->page->redirect($request, 'staff.show', ['id' => $id], 'Temporary password set. They will choose a new one when they log in.');
    }

    public function assignRole(Request $request): Response
    {
        $id = $request->routeInt('id');
        $branch = $request->string('branch_id');
        try {
            $this->service->assignRole($id, $request->int('role_id'), ctype_digit($branch) ? (int) $branch : null);
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'staff.show', ['id' => $id], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'staff.show', ['id' => $id], 'Role given.');
    }

    public function revokeRole(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->revokeRole($id, $request->routeInt('assignmentId'));
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'staff.show', ['id' => $id], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'staff.show', ['id' => $id], 'Role removed.');
    }
}

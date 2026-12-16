<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Repositories\PermissionRepository;
use App\Repositories\RoleRepository;
use App\Services\AccessGuard;
use App\Services\RoleService;

final class RoleController
{
    public function __construct(
        private readonly Page $page,
        private readonly RoleRepository $roles,
        private readonly PermissionRepository $permissions,
        private readonly RoleService $service,
        private readonly AccessGuard $guard,
    ) {
    }

    public function index(Request $request): Response
    {
        return $this->page->render('roles/index.twig', ['roles' => $this->roles->list(), 'nav' => 'roles']);
    }

    /** @param list<int> $selected @return array<string, mixed> */
    private function editor(?array $role, array $selected): array
    {
        return [
            'role' => $role,
            'catalogue' => $this->permissions->schoolCatalogue(),
            'selected' => $selected,
            'holds' => $role !== null && $this->guard->actorHoldsRole((int) $role['id']),
            'nav' => 'roles',
        ];
    }

    /** @return list<int> */
    private static function posted(Request $request): array
    {
        return array_map('intval', array_filter($request->array('permissions'), 'is_numeric'));
    }

    public function create(Request $request): Response
    {
        return $this->page->render('roles/form.twig', $this->editor(null, []));
    }

    public function store(Request $request): Response
    {
        try {
            $id = $this->service->create($request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'roles/form.twig', $this->editor(null, self::posted($request)), $e);
        }
        return $this->page->redirect($request, 'roles.edit', ['id' => $id], 'Role created.');
    }

    public function edit(Request $request): Response
    {
        $role = $this->service->find($request->routeInt('id'));
        return $this->page->render('roles/form.twig', $this->editor($role, $this->roles->permissionIds((int) $role['id'])));
    }

    public function update(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->update($id, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'roles/form.twig', $this->editor($this->service->find($id), self::posted($request)), $e);
        }
        return $this->page->redirect($request, 'roles.edit', ['id' => $id], 'Role saved. Staff with this role get the change on their next page.');
    }

    public function delete(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->delete($id);
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'roles.edit', ['id' => $id], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'roles.index', [], 'Role deleted.');
    }

    public function duplicate(Request $request): Response
    {
        try {
            $id = $this->service->duplicate($request->routeInt('id'));
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'roles.index', [], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'roles.edit', ['id' => $id], 'Copy made. Rename it and adjust its permissions.');
    }
}

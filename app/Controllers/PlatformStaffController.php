<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Repositories\PermissionRepository;
use App\Repositories\PlatformStaffRepository;
use App\Services\PlatformAccessService;

/** Platform staff accounts and platform roles in the platform portal. */
final class PlatformStaffController
{
    public function __construct(
        private readonly Page $page,
        private readonly PlatformStaffRepository $staff,
        private readonly PermissionRepository $permissions,
        private readonly PlatformAccessService $service,
    ) {
    }

    public function index(Request $request): Response
    {
        return $this->page->render('platform/staff/index.twig', [
            'members' => $this->staff->list(['q' => $request->string('q'), 'status' => $request->string('status')], $request->int('page', 1)),
            'nav' => 'staff',
        ], ['results' => 'platform/staff/_table.twig']);
    }

    public function create(Request $request): Response
    {
        return $this->page->render('platform/staff/form.twig', ['member' => null, 'roleOptions' => $this->roleOptions(), 'nav' => 'staff']);
    }

    public function store(Request $request): Response
    {
        try {
            $id = $this->service->createMember($request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'platform/staff/form.twig', ['member' => null, 'roleOptions' => $this->roleOptions(), 'nav' => 'staff'], $e);
        }
        return $this->page->redirect($request, 'platform.staff.show', ['id' => $id], 'Staff member added. Give them their temporary password; they choose their own when they first log in.');
    }

    public function show(Request $request): Response
    {
        $member = $this->service->member($request->routeInt('id'));
        return $this->page->render('platform/staff/show.twig', [
            'member' => $member,
            'assignments' => $this->staff->assignments((int) $member['id']),
            'roleOptions' => $this->roleOptions(),
            'nav' => 'staff',
        ]);
    }

    public function edit(Request $request): Response
    {
        return $this->page->render('platform/staff/form.twig', ['member' => $this->service->member($request->routeInt('id')), 'nav' => 'staff']);
    }

    public function update(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->updateMember($id, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'platform/staff/form.twig', ['member' => $this->service->member($id), 'nav' => 'staff'], $e);
        }
        return $this->page->redirect($request, 'platform.staff.show', ['id' => $id], 'Details saved.');
    }

    public function setActive(Request $request): Response
    {
        $id = $request->routeInt('id');
        $active = $request->string('active') === '1';
        try {
            $this->service->setActive($id, $active);
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'platform.staff.show', ['id' => $id], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'platform.staff.show', ['id' => $id], $active ? 'Account switched on.' : 'Account switched off. They can no longer log in.');
    }

    public function editPassword(Request $request): Response
    {
        return $this->page->render('platform/staff/password.twig', ['member' => $this->service->member($request->routeInt('id')), 'nav' => 'staff']);
    }

    public function resetPassword(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->resetPassword($id, $request->string('password'), $request->string('password_confirmation'));
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'platform/staff/password.twig', ['member' => $this->service->member($id), 'nav' => 'staff'], $e);
        }
        return $this->page->redirect($request, 'platform.staff.show', ['id' => $id], 'Temporary password set. They choose a new one when they next log in.');
    }

    public function assignRole(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->assignRole($id, $request->int('role_id'));
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'platform.staff.show', ['id' => $id], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'platform.staff.show', ['id' => $id], 'Role given.');
    }

    public function revokeRole(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->revokeRole($id, $request->routeInt('assignmentId'));
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'platform.staff.show', ['id' => $id], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'platform.staff.show', ['id' => $id], 'Role removed.');
    }

    public function roles(Request $request): Response
    {
        return $this->page->render('platform/roles/index.twig', ['roles' => $this->staff->roles(), 'nav' => 'roles']);
    }

    public function createRole(Request $request): Response
    {
        return $this->page->render('platform/roles/form.twig', $this->editor(null, []));
    }

    public function storeRole(Request $request): Response
    {
        try {
            $id = $this->service->createRole($request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'platform/roles/form.twig', $this->editor(null, self::posted($request)), $e);
        }
        return $this->page->redirect($request, 'platform.roles.edit', ['id' => $id], 'Role created.');
    }

    public function editRole(Request $request): Response
    {
        $role = $this->service->role($request->routeInt('id'));
        return $this->page->render('platform/roles/form.twig', $this->editor($role, $this->staff->permissionIds((int) $role['id'])));
    }

    public function updateRole(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->updateRole($id, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'platform/roles/form.twig', $this->editor($this->service->role($id), self::posted($request)), $e);
        }
        return $this->page->redirect($request, 'platform.roles.edit', ['id' => $id], 'Role saved. Staff with this role get the change on their next page.');
    }

    public function deleteRole(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->deleteRole($id);
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'platform.roles.edit', ['id' => $id], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'platform.roles', [], 'Role deleted.');
    }

    /** @return list<array{value: int, label: string}> */
    private function roleOptions(): array
    {
        return array_map(static fn (array $r): array => ['value' => (int) $r['id'], 'label' => (string) $r['name']], $this->staff->roles());
    }

    /**
     * @param array<string, mixed>|null $role
     * @param list<int> $selected
     * @return array<string, mixed>
     */
    private function editor(?array $role, array $selected): array
    {
        return [
            'role' => $role,
            'catalogue' => $this->permissions->platformCatalogue(),
            'selected' => $selected,
            'holds' => $role !== null && $this->service->actorHoldsRole((int) $role['id']),
            'nav' => 'roles',
        ];
    }

    /** @return list<int> */
    private static function posted(Request $request): array
    {
        return array_map('intval', array_filter($request->array('permissions'), 'is_numeric'));
    }
}

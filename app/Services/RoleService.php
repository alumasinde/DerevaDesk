<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Repositories\PermissionRepository;
use App\Repositories\RoleRepository;
use App\Repositories\UserRepository;
use App\Support\Validator;

/** The owner's role editor: school roles and the permissions each holds. */
final class RoleService
{
    public function __construct(
        private readonly Database $db,
        private readonly RoleRepository $roles,
        private readonly PermissionRepository $permissions,
        private readonly UserRepository $users,
        private readonly AccessGuard $guard,
        private readonly AuditService $audit,
    ) {
    }

    /** @return array<string, mixed> */
    public function find(int $id): array
    {
        return $this->roles->find($id) ?? throw HttpException::notFound();
    }

    /**
     * @param array<string, mixed> $input
     * @return array{0: array<string, mixed>, 1: list<int>}
     */
    private function clean(array $input, ?int $exceptId): array
    {
        $v = new Validator($input);
        $values = [
            'name' => $v->text('name', 'a role name', true, 80),
            'description' => $v->text('description', 'a description', false, 255),
            'default_scope_all_branches' => $v->boolean('default_scope_all_branches') ? 1 : 0,
        ];
        if ($values['name'] !== null && $this->roles->nameTaken($values['name'], $exceptId)) {
            $v->error('name', 'Another role already has this name.');
        }
        $allowed = $this->permissions->schoolPermissionIds();
        $chosen = [];
        $raw = $input['permissions'] ?? [];
        foreach (is_array($raw) ? $raw : [] as $id) {
            if (is_scalar($id) && ctype_digit((string) $id) && in_array((int) $id, $allowed, true)) {
                $chosen[] = (int) $id;
            }
        }
        $v->throwIfFailed();
        return [$values, array_values(array_unique($chosen))];
    }

    /** @param array<string, mixed> $input */
    public function create(array $input): int
    {
        [$values, $permissionIds] = $this->clean($input, null);
        $this->guard->ensureCanGrant(array_values($this->permissions->codesFor($permissionIds)), null);
        return $this->db->transaction(function () use ($values, $permissionIds): int {
            $id = $this->roles->create($values + ['is_template' => 0, 'is_locked' => 0, 'is_platform' => 0]);
            $this->roles->setPermissions($id, $permissionIds);
            $this->audit->record('create', 'role', $id, ['name' => $values['name'], 'permissions' => count($permissionIds)]);
            return $id;
        });
    }

    /** @param array<string, mixed> $input */
    public function update(int $id, array $input): void
    {
        $role = $this->find($id);
        if ((int) $role['is_locked'] === 1) {
            throw new HttpException(403, 'The ' . $role['name'] . ' role is locked and always holds every permission.');
        }
        if ($this->guard->actorHoldsRole($id)) {
            throw new HttpException(403, "You can't edit a role you hold yourself. Ask another owner.");
        }
        [$values, $permissionIds] = $this->clean($input, $id);
        $before = $this->roles->permissionIds($id);
        $added = array_values(array_diff($permissionIds, $before));
        $removed = array_values(array_diff($before, $permissionIds));
        $codes = $this->permissions->codesFor([...$added, ...$removed]);
        // Adding or taking away a permission both need the actor to hold it.
        $this->guard->ensureCanGrant(array_values($codes), null);

        $this->db->transaction(function () use ($id, $values, $permissionIds, $added, $removed, $codes, $role): void {
            $this->roles->update($id, $values);
            $this->roles->setPermissions($id, $permissionIds);
            $this->users->bumpAccessVersion($this->roles->userIdsWithRole($id));
            $this->guard->ensureGuardian();
            $details = AuditService::diff($role, $values);
            if ($added !== [] || $removed !== []) {
                $details['added'] = array_values(array_intersect_key($codes, array_flip($added)));
                $details['removed'] = array_values(array_intersect_key($codes, array_flip($removed)));
                $this->audit->record('permission_change', 'role', $id, $details);
            } elseif ($details !== []) {
                $this->audit->record('update', 'role', $id, $details);
            }
        });
    }

    public function delete(int $id): void
    {
        $role = $this->find($id);
        if ((int) $role['is_locked'] === 1) {
            throw new HttpException(403, 'The ' . $role['name'] . " role can't be deleted.");
        }
        if ($this->guard->actorHoldsRole($id)) {
            throw new HttpException(403, "You can't delete a role you hold yourself.");
        }
        $this->guard->ensureCanGrant($this->guard->roleCodes($id), null);
        $this->db->transaction(function () use ($id, $role): void {
            $userIds = $this->roles->userIdsWithRole($id);
            $this->roles->softDelete($id);
            $this->users->bumpAccessVersion($userIds);
            $this->guard->ensureGuardian();
            $this->audit->record('delete', 'role', $id, ['name' => $role['name'], 'users' => count($userIds)]);
        });
    }

    /** Copies a role's permissions into a new role. */
    public function duplicate(int $id): int
    {
        $role = $this->find($id);
        $name = $role['name'] . ' (copy)';
        for ($n = 2; $this->roles->nameTaken($name); $n++) {
            $name = $role['name'] . " (copy {$n})";
        }
        return $this->create([
            'name' => $name,
            'description' => $role['description'],
            'default_scope_all_branches' => $role['default_scope_all_branches'] ? '1' : '',
            'permissions' => array_map('strval', $this->roles->permissionIds($id)),
        ]);
    }
}

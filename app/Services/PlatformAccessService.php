<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Repositories\PermissionRepository;
use App\Repositories\PlatformStaffRepository;
use App\Repositories\UserRepository;
use App\Support\Validator;

/**
 * Platform staff accounts and platform roles, managed from the platform portal.
 *
 * The same safety rules as a school's roles (docs/11): nobody grants or takes away a
 * permission they don't hold, nobody changes their own account's roles or switches
 * themselves off, and the platform always keeps an active person who can hand out
 * roles and edit them. Every change goes to the platform audit log.
 */
final class PlatformAccessService
{
    /** The platform must always keep an active person holding both of these. */
    public const KEEPER_PERMISSIONS = ['platform.staff.assign_roles', 'platform.roles.update'];

    public function __construct(
        private readonly Database $db,
        private readonly Auth $auth,
        private readonly PlatformStaffRepository $staff,
        private readonly PermissionRepository $permissions,
        private readonly UserRepository $users,
        private readonly AuditService $audit,
        private readonly Config $config,
    ) {
    }

    /** @return array<string, mixed> */
    public function member(int $id): array
    {
        return $this->staff->find($id) ?? throw HttpException::notFound();
    }

    /** @return array<string, mixed> */
    public function role(int $id): array
    {
        return $this->staff->role($id) ?? throw HttpException::notFound();
    }

    /** @param array<string, mixed> $input */
    public function createMember(array $input): int
    {
        $this->auth->require('platform.staff.create');
        $errors = [];
        try {
            $values = $this->details($input, null);
        } catch (ValidationException $e) {
            $errors = $e->errors;
            $values = [];
        }
        $password = (string) ($input['password'] ?? '');
        $errors += AuthService::passwordErrors($password, (string) ($input['password_confirmation'] ?? ''), 'password');
        $roleId = ctype_digit((string) ($input['role_id'] ?? '')) ? (int) $input['role_id'] : 0;
        if ($this->staff->role($roleId) === null) {
            $errors['role_id'] = 'Choose a platform role.';
        } elseif (!$this->auth->can('platform.staff.assign_roles')) {
            $errors['role_id'] = 'You need permission to give platform roles.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $this->ensureCanGrant($this->roleCodes($roleId));
        return $this->db->transaction(function () use ($values, $password, $roleId): int {
            $id = $this->staff->create($values + ['password_hash' => password_hash($password, PASSWORD_DEFAULT), 'must_change_password' => 1]);
            $this->audit->record('create', 'platform_user', $id, ['name' => trim($values['first_name'] . ' ' . $values['last_name'])], null);
            $assignmentId = $this->staff->assign($id, $roleId, $this->auth->id());
            $this->audit->record('role_assign', 'platform_user', $id, ['role' => $this->role($roleId)['name'], 'assignment_id' => $assignmentId], null);
            return $id;
        });
    }

    /** @param array<string, mixed> $input */
    public function updateMember(int $id, array $input): void
    {
        $this->auth->require('platform.staff.update');
        $member = $this->member($id);
        if ($this->auth->id() !== $id) {
            $this->ensureCanManage($id);
        }
        $values = $this->details($input, $id);
        $this->staff->update($id, $values);
        $changes = AuditService::diff($member, $values);
        if ($changes !== []) {
            $this->audit->record('update', 'platform_user', $id, $changes, null);
        }
    }

    public function setActive(int $id, bool $active): void
    {
        $this->auth->require('platform.staff.deactivate');
        $this->member($id);
        $this->ensureNotSelf($id, "You can't switch off your own account.");
        $this->ensureCanManage($id);
        $this->db->transaction(function () use ($id, $active): void {
            $this->staff->update($id, ['is_active' => $active ? 1 : 0]);
            $this->staff->bumpAccessVersion([$id]);
            $this->ensureKeeper();
            $this->audit->record('update', 'platform_user', $id, ['is_active' => $active], null);
        });
    }

    public function resetPassword(int $id, string $password, string $confirm): void
    {
        if ($this->config->bool('APP_DEMO')) {
            throw new ValidationException(['_form' => 'Password changes are off on this demo.']);
        }
        $this->auth->require('platform.staff.reset_password');
        $this->member($id);
        $this->ensureNotSelf($id, 'Change your own password from your account page.');
        $this->ensureCanManage($id);
        $errors = AuthService::passwordErrors($password, $confirm, 'password');
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $this->staff->update($id, ['password_hash' => password_hash($password, PASSWORD_DEFAULT), 'must_change_password' => 1]);
        $this->staff->bumpAccessVersion([$id]);
        $this->audit->record('password_reset', 'platform_user', $id, null, null);
    }

    public function assignRole(int $userId, int $roleId): void
    {
        $this->auth->require('platform.staff.assign_roles');
        $this->member($userId);
        $this->ensureNotSelf($userId);
        $role = $this->staff->role($roleId);
        if ($role === null) {
            throw ValidationException::single('role_id', 'Choose a platform role.');
        }
        if ($this->staff->hasRole($userId, $roleId)) {
            throw ValidationException::single('role_id', 'They already have this role.');
        }
        $this->ensureCanGrant($this->roleCodes($roleId));
        $this->db->transaction(function () use ($userId, $roleId, $role): void {
            $assignmentId = $this->staff->assign($userId, $roleId, $this->auth->id());
            $this->staff->bumpAccessVersion([$userId]);
            $this->audit->record('role_assign', 'platform_user', $userId, ['role' => $role['name'], 'assignment_id' => $assignmentId], null);
        });
    }

    public function revokeRole(int $userId, int $assignmentId): void
    {
        $this->auth->require('platform.staff.assign_roles');
        $this->member($userId);
        $this->ensureNotSelf($userId);
        $assignment = $this->staff->assignment($assignmentId);
        if ($assignment === null || (int) $assignment['user_id'] !== $userId) {
            throw HttpException::notFound();
        }
        $this->ensureCanGrant($this->roleCodes((int) $assignment['role_id']));
        $this->db->transaction(function () use ($userId, $assignmentId, $assignment): void {
            $this->staff->revoke($assignmentId);
            $this->staff->bumpAccessVersion([$userId]);
            $this->ensureKeeper();
            $this->audit->record('role_revoke', 'platform_user', $userId, ['role_id' => (int) $assignment['role_id']], null);
        });
    }

    /** @param array<string, mixed> $input */
    public function createRole(array $input): int
    {
        $this->auth->require('platform.roles.create');
        [$values, $permissionIds] = $this->cleanRole($input, null);
        $this->ensureCanGrant(array_values($this->permissions->codesFor($permissionIds)));
        return $this->db->transaction(function () use ($values, $permissionIds): int {
            $id = $this->staff->createRole($values);
            $this->staff->setPermissions($id, $permissionIds);
            $this->audit->record('create', 'platform_role', $id, ['name' => $values['name'], 'permissions' => count($permissionIds)], null);
            return $id;
        });
    }

    /** @param array<string, mixed> $input */
    public function updateRole(int $id, array $input): void
    {
        $this->auth->require('platform.roles.update');
        $role = $this->role($id);
        $this->ensureEditable($role, 'edit');
        [$values, $permissionIds] = $this->cleanRole($input, $id);
        $before = $this->staff->permissionIds($id);
        $added = array_values(array_diff($permissionIds, $before));
        $removed = array_values(array_diff($before, $permissionIds));
        $codes = $this->permissions->codesFor([...$added, ...$removed]);
        $this->ensureCanGrant(array_values($codes));
        $this->db->transaction(function () use ($id, $role, $values, $permissionIds, $added, $removed, $codes): void {
            $this->staff->updateRole($id, $values);
            $this->staff->setPermissions($id, $permissionIds);
            $this->staff->bumpAccessVersion($this->staff->userIdsWithRole($id));
            $this->ensureKeeper();
            $details = AuditService::diff($role, $values);
            if ($added !== [] || $removed !== []) {
                $details['added'] = array_values(array_intersect_key($codes, array_flip($added)));
                $details['removed'] = array_values(array_intersect_key($codes, array_flip($removed)));
                $this->audit->record('permission_change', 'platform_role', $id, $details, null);
            } elseif ($details !== []) {
                $this->audit->record('update', 'platform_role', $id, $details, null);
            }
        });
    }

    public function deleteRole(int $id): void
    {
        $this->auth->require('platform.roles.delete');
        $role = $this->role($id);
        $this->ensureEditable($role, 'delete');
        $this->ensureCanGrant($this->roleCodes($id));
        $this->db->transaction(function () use ($id, $role): void {
            $userIds = $this->staff->userIdsWithRole($id);
            $this->staff->deleteRole($id);
            $this->staff->bumpAccessVersion($userIds);
            $this->ensureKeeper();
            $this->audit->record('delete', 'platform_role', $id, ['name' => $role['name'], 'staff' => count($userIds)], null);
        });
    }

    /** The actor holds this role themselves. */
    public function actorHoldsRole(int $roleId): bool
    {
        $id = $this->auth->id();
        return $id !== null && in_array($id, $this->staff->userIdsWithRole($roleId), true);
    }

    /** @return list<string> */
    public function roleCodes(int $roleId): array
    {
        return array_values($this->permissions->codesFor($this->staff->permissionIds($roleId)));
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function details(array $input, ?int $exceptId): array
    {
        $v = new Validator($input);
        $values = [
            'first_name' => $v->name('first_name', 'a first name'),
            'middle_name' => $v->name('middle_name', 'a middle name', false),
            'last_name' => $v->name('last_name', 'a last name'),
            'phone' => $v->phone('phone'),
            'email' => $v->email('email'),
        ];
        if ($values['phone'] !== null && !$v->hasError('phone') && $this->users->phoneTakenAcrossSchools($values['phone'], $exceptId)) {
            $v->error('phone', 'Another account already uses this phone.');
        }
        if ($values['email'] !== null && !$v->hasError('email') && $this->users->emailTakenAcrossSchools($values['email'], $exceptId)) {
            $v->error('email', 'Another account already uses this email.');
        }
        $v->throwIfFailed();
        return $values;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{0: array<string, mixed>, 1: list<int>}
     */
    private function cleanRole(array $input, ?int $exceptId): array
    {
        $v = new Validator($input);
        $values = [
            'name' => $v->text('name', 'a role name', true, 80),
            'description' => $v->text('description', 'a description', false, 255),
        ];
        if ($values['name'] !== null && $this->staff->roleNameTaken($values['name'], $exceptId)) {
            $v->error('name', 'Another platform role already has this name.');
        }
        $allowed = $this->permissions->platformPermissionIds();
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

    /** @param array<string, mixed> $role */
    private function ensureEditable(array $role, string $what): void
    {
        if ((int) $role['is_locked'] === 1) {
            throw new HttpException(403, 'The ' . $role['name'] . " role is locked: it always holds every platform permission, so you can't {$what} it.");
        }
        if ($this->actorHoldsRole((int) $role['id'])) {
            throw new HttpException(403, "You can't {$what} a role you hold yourself. Ask someone else.");
        }
    }

    /** @param list<string> $codes */
    private function ensureCanGrant(array $codes): void
    {
        $missing = array_values(array_filter($codes, fn (string $code): bool => !$this->auth->can($code)));
        if ($missing !== []) {
            sort($missing);
            throw new ValidationException(['_form' => "You can't give or take away permissions you don't hold yourself: " . implode(', ', array_slice($missing, 0, 6)) . (count($missing) > 6 ? ' and ' . (count($missing) - 6) . ' more' : '') . '.']);
        }
    }

    /**
     * Nobody edits, switches off or resets the password of a colleague who holds platform
     * permissions they don't: that would let a support agent take over an admin's account.
     */
    private function ensureCanManage(int $userId): void
    {
        foreach ($this->permissions->effectiveForUser($userId, null) as $p) {
            if (!$this->auth->can($p['code'])) {
                throw new ValidationException(['_form' => 'This person has access you don\'t have, so only someone with at least their access can change their account.']);
            }
        }
    }

    private function ensureNotSelf(int $userId, string $message = "You can't change your own roles. Ask someone else."): void
    {
        if ($this->auth->id() === $userId) {
            throw new HttpException(403, $message);
        }
    }

    /** Call at the end of a transaction that changed roles or staff; throws so it rolls back. */
    private function ensureKeeper(): void
    {
        if ($this->staff->countHolding(self::KEEPER_PERMISSIONS) === 0) {
            throw new ValidationException(['_form' => 'This would leave nobody able to give platform roles and edit them. Give another active person the Platform admin role first.']);
        }
    }
}

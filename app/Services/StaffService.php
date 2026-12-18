<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Repositories\BranchRepository;
use App\Repositories\RoleRepository;
use App\Repositories\UserRepository;
use App\Support\Validator;

/** Staff accounts of a school, and the roles they hold per branch. */
final class StaffService
{
    public function __construct(
        private readonly Database $db,
        private readonly Auth $auth,
        private readonly UserRepository $users,
        private readonly RoleRepository $roles,
        private readonly BranchRepository $branches,
        private readonly AccessGuard $guard,
        private readonly AuditService $audit,
        private readonly Config $config,
    ) {
    }

    /** @return array<string, mixed> */
    public function find(int $id, bool $withDeleted = false): array
    {
        $user = $this->users->find($id, $withDeleted);
        if ($user === null || !$this->visible($id)) {
            throw HttpException::notFound();
        }
        return $user;
    }

    /** Branch-limited viewers only see staff who hold a role in one of their branches. */
    private function visible(int $userId): bool
    {
        $scope = $this->auth->branchScope('staff.view');
        if ($scope === null) {
            return true;
        }
        foreach ($this->roles->assignments($userId) as $assignment) {
            if ($assignment['branch_id'] !== null && in_array((int) $assignment['branch_id'], $scope, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed> cleaned values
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

    /** @param array<string, mixed> $input */
    public function create(array $input): int
    {
        $values = $this->details($input, null);
        $password = (string) ($input['password'] ?? '');
        $errors = AuthService::passwordErrors($password, (string) ($input['password_confirmation'] ?? ''), 'password');
        $roleId = (int) ($input['role_id'] ?? 0);
        $branchId = ctype_digit((string) ($input['branch_id'] ?? '')) ? (int) $input['branch_id'] : null;
        if ($this->roles->find($roleId) === null) {
            $errors['role_id'] = 'Choose a role.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        return $this->db->transaction(function () use ($values, $password, $roleId, $branchId): int {
            $id = $this->users->create($values + ['password_hash' => password_hash($password, PASSWORD_DEFAULT), 'must_change_password' => 1]);
            $this->audit->record('create', 'user', $id, ['name' => trim($values['first_name'] . ' ' . $values['last_name'])]);
            $this->assignRole($id, $roleId, $branchId, true);
            return $id;
        });
    }

    /** @param array<string, mixed> $input */
    public function update(int $id, array $input): void
    {
        $user = $this->find($id);
        if ($this->auth->id() !== $id) {
            $this->guard->ensureCanManage($id, 'staff.update');
        }
        $values = $this->details($input, $id);
        $this->users->update($id, $values);
        $this->audit->record('update', 'user', $id, AuditService::diff($user, $values));
    }

    public function setActive(int $id, bool $active): void
    {
        $this->find($id);
        $this->guard->ensureNotSelf($id, "You can't switch off your own account.");
        $this->guard->ensureCanManage($id, 'staff.deactivate');
        $this->db->transaction(function () use ($id, $active): void {
            $this->users->update($id, ['is_active' => $active ? 1 : 0]);
            $this->users->bumpAccessVersion([$id]);
            $this->guard->ensureGuardian();
            $this->audit->record('update', 'user', $id, ['is_active' => $active]);
        });
    }

    public function delete(int $id): void
    {
        $this->find($id);
        $this->guard->ensureNotSelf($id, "You can't delete your own account.");
        $this->guard->ensureCanManage($id, 'staff.delete');
        $this->db->transaction(function () use ($id): void {
            $this->users->softDelete($id);
            $this->guard->ensureGuardian();
            $this->audit->record('delete', 'user', $id);
        });
    }

    public function restore(int $id): void
    {
        $user = $this->find($id, true);
        if ($user['deleted_at'] === null) {
            return;
        }
        $this->guard->ensureCanManage($id, 'staff.restore');
        if ($this->users->phoneTakenAcrossSchools((string) $user['phone'], $id) || ($user['email'] !== null && $this->users->emailTakenAcrossSchools((string) $user['email'], $id))) {
            throw new ValidationException(['_form' => 'Another account now uses this phone or email, so this one cannot come back.']);
        }
        $this->users->restore($id);
        $this->audit->record('restore', 'user', $id);
    }

    public function resetPassword(int $id, string $password, string $confirm): void
    {
        if ($this->config->bool('APP_DEMO')) {
            throw new ValidationException(['_form' => 'Password changes are off on this demo.']);
        }
        $this->find($id);
        $this->guard->ensureNotSelf($id, 'Change your own password from your account page.');
        $this->guard->ensureCanManage($id, 'staff.reset_password');
        $errors = AuthService::passwordErrors($password, $confirm, 'password');
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $this->users->update($id, ['password_hash' => password_hash($password, PASSWORD_DEFAULT), 'must_change_password' => 1]);
        $this->users->bumpAccessVersion([$id]);
        $this->audit->record('password_reset', 'user', $id);
    }

    /** Gives a role to a user in one branch, or all branches when $branchId is null. */
    public function assignRole(int $userId, int $roleId, ?int $branchId, bool $newUser = false): void
    {
        if (!$newUser) {
            $this->find($userId);
        }
        $this->guard->ensureNotSelf($userId);
        $role = $this->roles->find($roleId);
        if ($role === null) {
            throw ValidationException::single('role_id', 'Choose a role.');
        }
        if ($branchId !== null && $this->branches->find($branchId) === null) {
            throw ValidationException::single('branch_id', 'Choose a branch.');
        }
        if ((int) $role['is_locked'] === 1 && $branchId !== null) {
            throw ValidationException::single('branch_id', 'The ' . $role['name'] . ' role always covers all branches.');
        }
        if ($branchId === null ? !$this->auth->coversAllBranches('roles.assign') : !$this->auth->canInBranch('roles.assign', $branchId)) {
            throw new HttpException(403, $branchId === null ? 'Only someone who assigns roles on all branches can give an all-branches role.' : 'You can only give roles in your own branches.');
        }
        $this->guard->ensureCanGrant($this->guard->roleCodes($roleId), $branchId);
        if ($this->roles->hasAssignment($userId, $roleId, $branchId)) {
            throw ValidationException::single('role_id', 'They already have this role there.');
        }
        $this->db->transaction(function () use ($userId, $roleId, $branchId, $role): void {
            $assignmentId = $this->roles->assign($userId, $roleId, $branchId, $this->auth->id());
            $this->users->bumpAccessVersion([$userId]);
            $this->audit->record('role_assign', 'user', $userId, ['role' => $role['name'], 'branch_id' => $branchId, 'assignment_id' => $assignmentId]);
        });
    }

    public function revokeRole(int $userId, int $assignmentId): void
    {
        $this->find($userId);
        $this->guard->ensureNotSelf($userId);
        $assignment = $this->roles->findAssignment($assignmentId);
        if ($assignment === null || (int) $assignment['user_id'] !== $userId) {
            throw HttpException::notFound();
        }
        $branchId = $assignment['branch_id'] === null ? null : (int) $assignment['branch_id'];
        if ($branchId === null ? !$this->auth->coversAllBranches('roles.assign') : !$this->auth->canInBranch('roles.assign', $branchId)) {
            throw new HttpException(403, 'You can only remove roles in your own branches.');
        }
        $this->guard->ensureCanGrant($this->guard->roleCodes((int) $assignment['role_id']), $branchId);
        $this->db->transaction(function () use ($userId, $assignmentId, $assignment): void {
            $this->roles->revoke($assignmentId);
            $this->users->bumpAccessVersion([$userId]);
            $this->guard->ensureGuardian();
            $this->audit->record('role_revoke', 'user', $userId, ['role_id' => (int) $assignment['role_id'], 'branch_id' => $assignment['branch_id']]);
        });
    }
}

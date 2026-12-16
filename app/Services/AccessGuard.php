<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\TenantContext;
use App\Core\ValidationException;
use App\Repositories\PermissionRepository;
use App\Repositories\RoleRepository;

/**
 * The role safety rules from docs/11: nobody grants what they don't hold,
 * nobody changes their own roles, and every school keeps a guardian.
 */
final class AccessGuard
{
    /** A school must always keep an active user with these on all branches. */
    public const GUARDIAN_PERMISSIONS = ['roles.assign', 'settings.manage'];

    /** @var list<array{code: string, branch_id: int|null}>|null the actor's roles before the plan filter */
    private ?array $rawActorPermissions = null;

    public function __construct(
        private readonly Auth $auth,
        private readonly RoleRepository $roles,
        private readonly PermissionRepository $permissions,
        private readonly TenantContext $tenant,
    ) {
    }

    /** Call at the end of a transaction that changed roles or users; throws so it rolls back. */
    public function ensureGuardian(): void
    {
        if ($this->roles->countGuardians(self::GUARDIAN_PERMISSIONS) === 0) {
            throw new ValidationException(['_form' => 'This would leave nobody able to manage roles and settings. Give another active user the Owner role first.']);
        }
    }

    /**
     * The actor must hold every code, in the given branch or (for null) on all branches.
     * Codes the school's plan leaves out are checked against the roles the actor holds,
     * since the plan hides them from the actor's live permissions: an owner can still hand
     * on a role that carries them, but nobody else can slip one into a role.
     *
     * @param list<string> $codes
     */
    public function ensureCanGrant(array $codes, ?int $branchId): void
    {
        $missing = [];
        foreach ($codes as $code) {
            if (!$this->actorHolds($code, $branchId)) {
                $missing[] = $code;
            }
        }
        if ($missing !== []) {
            sort($missing);
            $missing = array_values(array_unique($missing));
            throw new ValidationException(['_form' => "You can't grant permissions you don't hold yourself" . ($branchId === null ? ' on all branches' : ' in that branch') . ': ' . implode(', ', array_slice($missing, 0, 6)) . (count($missing) > 6 ? ' and ' . (count($missing) - 6) . ' more' : '') . '.']);
        }
    }

    /**
     * Before one staff member edits, switches off, deletes, restores or resets the password
     * of another: the actor needs the action in a branch where the target works (or on all
     * branches), and must hold everything the target holds, where the target holds it.
     * Without this, anyone allowed to reset passwords could reset the owner's and sign in as them.
     */
    public function ensureCanManage(int $userId, string $action): void
    {
        $held = $this->permissions->effectiveForUser($userId, $this->tenant->schoolId());
        $branches = array_unique(array_map(static fn (array $p): ?int => $p['branch_id'], $held), SORT_REGULAR);
        $allowed = $this->auth->coversAllBranches($action);
        foreach ($branches as $branchId) {
            $allowed = $allowed || ($branchId !== null && $this->auth->canInBranch($action, $branchId));
        }
        if (!$allowed) {
            throw new ValidationException(['_form' => "You can't manage staff outside your branches."]);
        }
        foreach ($held as $p) {
            if (!$this->actorHolds($p['code'], $p['branch_id'])) {
                throw new ValidationException(['_form' => 'This person has access you don\'t have, so only someone with at least their access can change their account.']);
            }
        }
    }

    private function actorHolds(string $code, ?int $branchId): bool
    {
        if ($this->tenant->has() && PlanFeatures::blockedFeature($code, $this->tenant->school()) !== null) {
            $actor = $this->auth->id();
            if ($actor === null) {
                return false;
            }
            $this->rawActorPermissions ??= $this->permissions->effectiveForUser($actor, $this->tenant->schoolId());
            foreach ($this->rawActorPermissions as $p) {
                if ($p['code'] === $code && ($p['branch_id'] === null || $p['branch_id'] === $branchId)) {
                    return true;
                }
            }
            return false;
        }
        return $branchId === null ? $this->auth->coversAllBranches($code) : $this->auth->canInBranch($code, $branchId);
    }

    /** @return list<string> */
    public function roleCodes(int $roleId): array
    {
        return array_values($this->permissions->codesFor($this->roles->permissionIds($roleId)));
    }

    public function ensureNotSelf(int $userId, string $message = "You can't change your own roles. Ask another owner."): void
    {
        if ($this->auth->id() === $userId) {
            throw new HttpException(403, $message);
        }
    }

    /** The actor holds this role themselves (any scope). */
    public function actorHoldsRole(int $roleId): bool
    {
        $id = $this->auth->id();
        return $id !== null && in_array($id, $this->roles->userIdsWithRole($roleId), true);
    }
}

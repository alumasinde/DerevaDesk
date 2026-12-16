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
     * Codes the school's plan leaves out are skipped: they do nothing until the plan changes,
     * and an owner must still be able to hand on a role that carries them.
     *
     * @param list<string> $codes
     */
    public function ensureCanGrant(array $codes, ?int $branchId): void
    {
        $missing = [];
        foreach ($codes as $code) {
            if ($this->tenant->has() && PlanFeatures::blockedFeature($code, $this->tenant->school()) !== null) {
                continue;
            }
            $ok = $branchId === null ? $this->auth->coversAllBranches($code) : $this->auth->canInBranch($code, $branchId);
            if (!$ok) {
                $missing[] = $code;
            }
        }
        if ($missing !== []) {
            sort($missing);
            throw new ValidationException(['_form' => "You can't grant permissions you don't hold yourself" . ($branchId === null ? ' on all branches' : ' in that branch') . ': ' . implode(', ', array_slice($missing, 0, 6)) . (count($missing) > 6 ? ' and ' . (count($missing) - 6) . ' more' : '') . '.']);
        }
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

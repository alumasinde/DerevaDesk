<?php

declare(strict_types=1);

namespace App\Core;

/**
 * The signed-in user of this request and their effective permissions.
 * Permissions map a code to the branches it applies to: null means all
 * branches, a list means only those branch ids.
 */
final class Auth
{
    /** @var array<string, mixed>|null */
    private ?array $user = null;

    /** @var array<string, list<int>|null> */
    private array $permissions = [];

    /**
     * @param array<string, mixed> $user
     * @param array<string, list<int>|null> $permissions
     */
    /**
     * A short fingerprint of the password hash, kept in the session at sign-in. When the
     * password changes (or someone resets it), every other session stops matching and ends.
     */
    public static function passwordStamp(string $passwordHash): string
    {
        return substr(hash('sha256', $passwordHash), 0, 20);
    }

    public function login(array $user, array $permissions): void
    {
        $this->user = $user;
        $this->permissions = $permissions;
    }

    public function check(): bool
    {
        return $this->user !== null;
    }

    /** @return array<string, mixed>|null */
    public function user(): ?array
    {
        return $this->user;
    }

    public function id(): ?int
    {
        return $this->user === null ? null : (int) $this->user['id'];
    }

    public function can(string $permission): bool
    {
        return array_key_exists($permission, $this->permissions);
    }

    public function canAny(string ...$permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($this->can($permission)) {
                return true;
            }
        }
        return false;
    }

    /** Branch ids the permission covers: null for all branches, [] when not held. */
    public function branchScope(string $permission): ?array
    {
        if (!$this->can($permission)) {
            return [];
        }
        return $this->permissions[$permission];
    }

    public function canInBranch(string $permission, ?int $branchId): bool
    {
        if (!$this->can($permission)) {
            return false;
        }
        $scope = $this->permissions[$permission];
        return $scope === null || ($branchId !== null && in_array($branchId, $scope, true));
    }

    public function coversAllBranches(string $permission): bool
    {
        return $this->can($permission) && $this->permissions[$permission] === null;
    }

    /** @return array<string, list<int>|null> */
    public function permissions(): array
    {
        return $this->permissions;
    }

    public function require(string $permission): void
    {
        if (!$this->can($permission)) {
            throw HttpException::forbidden();
        }
    }

    public function requireInBranch(string $permission, ?int $branchId): void
    {
        if (!$this->canInBranch($permission, $branchId)) {
            throw HttpException::forbidden();
        }
    }
}

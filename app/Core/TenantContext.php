<?php

declare(strict_types=1);

namespace App\Core;

use LogicException;

/**
 * The school (tenant) of the current request, set by the tenant middleware.
 * Tenant repositories read the school id from here for every query.
 */
final class TenantContext
{
    /** @var array<string, mixed>|null */
    private ?array $school = null;

    /** @param array<string, mixed> $school */
    public function set(array $school): void
    {
        $this->school = $school;
    }

    /** Leaves the school again (jobs and platform pages that act on one school for a moment). */
    public function clear(): void
    {
        $this->school = null;
    }

    public function has(): bool
    {
        return $this->school !== null;
    }

    public function schoolId(): int
    {
        if ($this->school === null) {
            throw new LogicException('No school in this request; tenant data needs the tenant middleware.');
        }
        return (int) $this->school['id'];
    }

    /** @return array<string, mixed> */
    public function school(): array
    {
        if ($this->school === null) {
            throw new LogicException('No school in this request.');
        }
        return $this->school;
    }

    public function slug(): string
    {
        return (string) $this->school()['slug'];
    }
}

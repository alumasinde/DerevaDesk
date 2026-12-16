<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\AccountClosureService;

/** Erases closed schools' personal details once RETENTION_DAYS_AFTER_CLOSURE has passed. Does nothing when it is not set. */
final class RetentionJob implements Job
{
    public function __construct(private readonly AccountClosureService $closures)
    {
    }

    public function name(): string
    {
        return 'retention';
    }

    public function interval(): int
    {
        return 86400;
    }

    public function run(): string
    {
        if ($this->closures->retentionDays() === null) {
            return 'retention period not set; nothing erased';
        }
        return sprintf('%d closed schools erased', $this->closures->eraseDue());
    }
}

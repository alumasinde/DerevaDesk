<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\StatusService;

/** Takes a reading of the app, M-Pesa callbacks and SMS sending for the status page's uptime bars. */
final class StatusJob implements Job
{
    public function __construct(private readonly StatusService $status)
    {
    }

    public function name(): string
    {
        return 'status';
    }

    public function interval(): int
    {
        return 300;
    }

    public function run(): string
    {
        return sprintf('%d readings taken', $this->status->sample());
    }
}

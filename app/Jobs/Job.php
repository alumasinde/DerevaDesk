<?php

declare(strict_types=1);

namespace App\Jobs;

/** A background job run by bin/cron. */
interface Job
{
    /** Name stored in job_runs. */
    public function name(): string;

    /** Seconds between runs. */
    public function interval(): int;

    /** Does one run across all schools and returns a short summary. */
    public function run(): string;
}

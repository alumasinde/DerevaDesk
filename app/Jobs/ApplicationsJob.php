<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Core\TenantContext;
use App\Repositories\SchoolRepository;
use App\Services\PublicPageService;
use Monolog\Logger;
use Throwable;

/**
 * Marks online applications expired when no deposit came within
 * PUBLIC_APPLICATION_EXPIRY_DAYS (docs/16). Runs hourly per school.
 */
final class ApplicationsJob implements Job
{
    public function __construct(
        private readonly SchoolRepository $schools,
        private readonly TenantContext $tenant,
        private readonly PublicPageService $pages,
        private readonly Logger $logger,
    ) {
    }

    public function name(): string
    {
        return 'applications';
    }

    public function interval(): int
    {
        return 3600;
    }

    public function run(): string
    {
        $expired = 0;
        $errors = 0;
        foreach ($this->schools->workingAcrossSchoolsForJobs() as $school) {
            $this->tenant->set($school);
            try {
                $expired += $this->pages->expireDue();
            } catch (Throwable $e) {
                $errors++;
                $this->logger->error('Application expiry failed for a school', ['school_id' => $school['id'], 'exception' => $e]);
            }
        }
        return sprintf('%d applications expired, %d errors', $expired, $errors);
    }
}

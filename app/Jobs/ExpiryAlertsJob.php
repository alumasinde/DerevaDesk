<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Core\Config;
use App\Core\TenantContext;
use App\Repositories\SchoolRepository;
use App\Services\ComplianceService;
use App\Services\PlanFeatures;
use DateTimeImmutable;
use DateTimeZone;
use Monolog\Logger;
use Throwable;

/**
 * Opens and closes compliance alerts for every working school. SMS notices are only queued
 * during the daytime hours set in .env, like fee reminders.
 */
final class ExpiryAlertsJob implements Job
{
    public function __construct(
        private readonly SchoolRepository $schools,
        private readonly TenantContext $tenant,
        private readonly ComplianceService $compliance,
        private readonly Config $config,
        private readonly Logger $logger,
    ) {
    }

    public function name(): string
    {
        return 'expiry_alerts';
    }

    public function interval(): int
    {
        return 3600;
    }

    public function run(): string
    {
        $hour = (int) (new DateTimeImmutable('now', new DateTimeZone($this->config->identity()['timezone'])))->format('G');
        $notify = $hour >= $this->config->int('REMINDER_SEND_FROM_HOUR', 8) && $hour < $this->config->int('REMINDER_SEND_TO_HOUR', 19);
        $totals = ['opened' => 0, 'closed' => 0, 'queued' => 0];
        $errors = 0;
        foreach ($this->schools->workingAcrossSchoolsForJobs() as $school) {
            if (!PlanFeatures::has($school, 'has_compliance')) {
                continue;
            }
            $this->tenant->set($school);
            try {
                foreach ($this->compliance->sync($notify) as $key => $n) {
                    $totals[$key] += $n;
                }
            } catch (Throwable $e) {
                $errors++;
                $this->logger->error('Expiry alerts failed for a school', ['school_id' => $school['id'], 'exception' => $e]);
            }
        }
        return sprintf('%d alerts opened, %d closed, %d SMS queued%s, %d errors', $totals['opened'], $totals['closed'], $totals['queued'], $notify ? '' : ' (outside sending hours)', $errors);
    }
}

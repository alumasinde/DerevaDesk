<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Core\TenantContext;
use App\Repositories\SchoolRepository;
use App\Repositories\SmsLogRepository;
use App\Services\SmsService;
use Monolog\Logger;
use Throwable;

/** Sends queued SMS through the configured provider. */
final class SmsQueueJob implements Job
{
    public function __construct(
        private readonly SmsLogRepository $log,
        private readonly SchoolRepository $schools,
        private readonly TenantContext $tenant,
        private readonly SmsService $sms,
        private readonly Logger $logger,
    ) {
    }

    public function name(): string
    {
        return 'sms_queue';
    }

    public function interval(): int
    {
        return 60;
    }

    public function run(): string
    {
        $counts = ['sent' => 0, 'queued' => 0, 'failed' => 0, 'error' => 0];
        foreach ($this->log->queuedAcrossSchools(200, SmsService::MAX_ATTEMPTS) as $row) {
            $school = $this->schools->findByIdAcrossSchoolsForPlatform($row['school_id']);
            if ($school === null) {
                continue;
            }
            $this->tenant->set($school);
            try {
                $status = $this->sms->deliver($row['id']);
                $counts[$status] = ($counts[$status] ?? 0) + 1;
            } catch (Throwable $e) {
                $counts['error']++;
                $this->logger->error('SMS could not be sent', ['sms_id' => $row['id'], 'exception' => $e]);
            }
        }
        return sprintf('%d sent, %d to retry, %d failed, %d errors', $counts['sent'], $counts['queued'], $counts['failed'], $counts['error']);
    }
}

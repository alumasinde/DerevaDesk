<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Core\Config;
use App\Core\TenantContext;
use App\Repositories\SchoolRepository;
use App\Services\ReminderService;
use App\Support\LocalTime;
use DateTimeImmutable;
use DateTimeZone;
use Monolog\Logger;
use Throwable;

/** Queues fee reminders, only during the daytime hours set in .env. */
final class RemindersJob implements Job
{
    public function __construct(
        private readonly SchoolRepository $schools,
        private readonly TenantContext $tenant,
        private readonly ReminderService $reminders,
        private readonly LocalTime $time,
        private readonly Config $config,
        private readonly Logger $logger,
    ) {
    }

    public function name(): string
    {
        return 'reminders';
    }

    public function interval(): int
    {
        return 900;
    }

    public function run(): string
    {
        $hour = (int) (new DateTimeImmutable('now', new DateTimeZone($this->config->identity()['timezone'])))->format('G');
        $from = $this->config->int('REMINDER_SEND_FROM_HOUR', 8);
        $to = $this->config->int('REMINDER_SEND_TO_HOUR', 19);
        if ($hour < $from || $hour >= $to) {
            return "Outside sending hours ({$from}:00 to {$to}:00)";
        }
        $queued = 0;
        $errors = 0;
        foreach ($this->schools->workingAcrossSchoolsForJobs() as $school) {
            $this->tenant->set($school);
            try {
                $queued += $this->reminders->run($this->time->today());
            } catch (Throwable $e) {
                $errors++;
                $this->logger->error('Reminders failed for a school', ['school_id' => $school['id'], 'exception' => $e]);
            }
        }
        return "{$queued} reminders queued, {$errors} errors";
    }
}

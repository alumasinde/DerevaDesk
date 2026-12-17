<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Core\Container;
use App\Repositories\JobRunRepository;
use Monolog\Logger;
use Throwable;

/** Runs each job whose interval has passed since it last started, and records the run. */
final class JobRunner
{
    /** @var list<class-string<Job>> */
    public const JOBS = [MpesaMatcherJob::class, BillingMatcherJob::class, BillingJob::class, ExpiryAlertsJob::class, SmsQueueJob::class, RemindersJob::class, BalanceCheckJob::class, StatusJob::class, RetentionJob::class, ApplicationsJob::class];

    public function __construct(
        private readonly Container $container,
        private readonly JobRunRepository $runs,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @param list<string> $only job names to run now whatever their interval (empty = the due ones)
     * @return array<string, string> job name => summary
     */
    public function runDue(array $only = [], ?int $now = null): array
    {
        $now ??= time();
        $last = $this->runs->all();
        $results = [];
        foreach (self::JOBS as $class) {
            /** @var Job $job */
            $job = $this->container->get($class);
            $name = $job->name();
            if ($only !== []) {
                if (!in_array($name, $only, true)) {
                    continue;
                }
            } else {
                $started = $last[$name]['last_started_at'] ?? null;
                if ($started !== null && strtotime($started . ' UTC') + $job->interval() - 5 > $now) {
                    continue;
                }
            }
            // Each job starts with no school selected; one that forgot to set its own
            // would otherwise read the school the previous job left behind.
            $this->container->get(\App\Core\TenantContext::class)->clear();
            $this->runs->started($name);
            try {
                $summary = $job->run();
                $this->runs->finished($name, true, $summary, null);
            } catch (Throwable $e) {
                $summary = 'failed: ' . $e->getMessage();
                $this->runs->finished($name, false, null, $e->getMessage());
                $this->logger->error("Job {$name} failed", ['exception' => $e]);
            }
            $results[$name] = $summary;
        }
        return $results;
    }
}

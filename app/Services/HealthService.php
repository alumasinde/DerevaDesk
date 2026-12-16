<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Container;
use App\Core\Database;
use App\Jobs\Job;
use App\Jobs\JobRunner;
use App\Repositories\BillingCallbackRepository;
use App\Repositories\JobRunRepository;
use App\Repositories\PlatformRepository;
use Throwable;

/**
 * How the system is doing, for the platform portal's health page and the public status page.
 * Three parts: the app (database and background jobs), M-Pesa callbacks (saved and processed
 * in time) and SMS sending (the queue moving, few failures). Each part is ok, degraded or down.
 */
final class HealthService
{
    /** A callback or queued SMS older than this, still not handled, counts as stuck. */
    public const STUCK_MINUTES = 15;

    public function __construct(
        private readonly Database $db,
        private readonly Container $container,
        private readonly JobRunRepository $runs,
        private readonly PlatformRepository $platform,
        private readonly BillingCallbackRepository $billingCallbacks,
    ) {
    }

    /**
     * @return list<array{name: string, interval: int, last_started_at: string|null, last_finished_at: string|null, last_ok: bool|null, last_summary: string|null, last_error: string|null, late: bool}>
     */
    public function jobs(?int $now = null): array
    {
        $now ??= time();
        $runs = $this->runs->all();
        $jobs = [];
        foreach (JobRunner::JOBS as $class) {
            /** @var Job $job */
            $job = $this->container->get($class);
            $run = $runs[$job->name()] ?? [];
            $started = $run['last_started_at'] ?? null;
            // Late: not started for three intervals (at least 15 minutes), so cron has likely stopped.
            $late = $started === null || strtotime($started . ' UTC') + max(900, 3 * $job->interval()) < $now;
            $jobs[] = [
                'name' => $job->name(),
                'interval' => $job->interval(),
                'last_started_at' => $started,
                'last_finished_at' => $run['last_finished_at'] ?? null,
                'last_ok' => isset($run['last_ok']) ? (int) $run['last_ok'] === 1 : null,
                'last_summary' => $run['last_summary'] ?? null,
                'last_error' => $run['last_error'] ?? null,
                'late' => $late,
            ];
        }
        return $jobs;
    }

    /**
     * The three parts with a level each (ok, degraded, down) and a plain line.
     *
     * @return array<string, array{level: string, detail: string}>
     */
    public function components(?int $now = null): array
    {
        $now ??= time();
        try {
            $dbOk = (int) $this->db->value('SELECT 1') === 1;
        } catch (Throwable) {
            $dbOk = false;
        }
        if (!$dbOk) {
            $down = ['level' => 'down', 'detail' => 'The database is not answering.'];
            return ['app' => $down, 'mpesa' => $down, 'sms' => $down];
        }
        $stuckBefore = gmdate('Y-m-d H:i:s', $now - self::STUCK_MINUTES * 60);
        $daySince = gmdate('Y-m-d H:i:s', $now - 86400);

        $jobs = $this->jobs($now);
        $late = array_values(array_filter($jobs, static fn (array $j): bool => $j['late']));
        $failed = array_values(array_filter($jobs, static fn (array $j): bool => $j['last_ok'] === false));
        $app = match (true) {
            count($late) === count($jobs) => ['level' => 'degraded', 'detail' => 'Background jobs have not run lately, so reminders and payment matching wait.'],
            $late !== [] || $failed !== [] => ['level' => 'degraded', 'detail' => 'Some background jobs are late or failed on their last run.'],
            default => ['level' => 'ok', 'detail' => 'The app and its background jobs are running.'],
        };

        $stuck = $this->platform->schoolCallbacksStuck($stuckBefore) + $this->billingCallbacks->countStuckAcrossSchools($stuckBefore);
        $mpesa = $stuck > 0
            ? ['level' => 'degraded', 'detail' => 'Some M-Pesa payments are received but not yet placed on accounts.']
            : ['level' => 'ok', 'detail' => 'M-Pesa payments are received and placed on accounts.'];

        $counts = $this->platform->smsCounts($daySince);
        $queuedStuck = $this->platform->smsStuck($stuckBefore);
        $done = ($counts['sent'] ?? 0) + ($counts['delivered'] ?? 0);
        $failedSms = $counts['failed'] ?? 0;
        $sms = match (true) {
            $queuedStuck > 0 && $done === 0 => ['level' => 'down', 'detail' => 'Text messages are waiting and none went out in the last day.'],
            $queuedStuck > 0 => ['level' => 'degraded', 'detail' => 'Text messages are going out late.'],
            $failedSms > 0 && $failedSms * 5 > $done + $failedSms => ['level' => 'degraded', 'detail' => 'More text messages than usual are failing.'],
            default => ['level' => 'ok', 'detail' => 'Text messages are going out.'],
        };
        return ['app' => $app, 'mpesa' => $mpesa, 'sms' => $sms];
    }

    /** @return array{sms: array<string, int>, sms_stuck: int, callbacks_day: int, school_callbacks_stuck: int, billing_callbacks_stuck: int} */
    public function numbers(?int $now = null): array
    {
        $now ??= time();
        $stuckBefore = gmdate('Y-m-d H:i:s', $now - self::STUCK_MINUTES * 60);
        return [
            'sms' => $this->platform->smsCounts(gmdate('Y-m-d H:i:s', $now - 86400)),
            'sms_stuck' => $this->platform->smsStuck($stuckBefore),
            'callbacks_day' => $this->platform->callbacksSince(gmdate('Y-m-d H:i:s', $now - 86400)),
            'school_callbacks_stuck' => $this->platform->schoolCallbacksStuck($stuckBefore),
            'billing_callbacks_stuck' => $this->billingCallbacks->countStuckAcrossSchools($stuckBefore),
        ];
    }
}

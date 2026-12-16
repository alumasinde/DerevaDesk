<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Core\TenantContext;
use App\Repositories\LookupRepository;
use App\Repositories\MpesaCallbackRepository;
use App\Repositories\MpesaStkRepository;
use App\Repositories\SchoolRepository;
use App\Services\MpesaMatcher;
use Monolog\Logger;
use Throwable;

/** Places saved M-Pesa callbacks on enrolments and closes STK pushes nobody answered. */
final class MpesaMatcherJob implements Job
{
    public const MAX_ATTEMPTS = 5;
    public const STK_TIMEOUT_MINUTES = 15;

    public function __construct(
        private readonly MpesaCallbackRepository $callbacks,
        private readonly MpesaStkRepository $stk,
        private readonly SchoolRepository $schools,
        private readonly LookupRepository $lookups,
        private readonly TenantContext $tenant,
        private readonly MpesaMatcher $matcher,
        private readonly Logger $logger,
    ) {
    }

    public function name(): string
    {
        return 'mpesa_matcher';
    }

    public function interval(): int
    {
        return 60;
    }

    public function run(): string
    {
        $counts = ['matched' => 0, 'review' => 0, 'duplicate' => 0, 'failed' => 0, 'ignored' => 0, 'error' => 0];
        foreach ($this->callbacks->pendingAcrossSchools(500, self::MAX_ATTEMPTS) as $row) {
            $school = $this->schools->findByIdAcrossSchoolsForPlatform($row['school_id']);
            if ($school === null) {
                continue;
            }
            $this->tenant->set($school);
            try {
                $counts[$this->matcher->process($row['id'])]++;
            } catch (Throwable $e) {
                $counts['error']++;
                $this->matcher->failed($row['id'], $e->getMessage());
                $this->logger->error('M-Pesa callback could not be processed', ['callback_id' => $row['id'], 'exception' => $e]);
            }
        }
        $expired = $this->stk->expirePendingAcrossSchools(
            gmdate('Y-m-d H:i:s', time() - self::STK_TIMEOUT_MINUTES * 60),
            $this->lookups->idFor('mpesa_stk_statuses', 'pending'),
            $this->lookups->idFor('mpesa_stk_statuses', 'failed'),
        );
        return sprintf('%d matched, %d to review, %d duplicate, %d STK not paid, %d errors, %d STK timed out',
            $counts['matched'], $counts['review'], $counts['duplicate'], $counts['failed'], $counts['error'], $expired);
    }
}

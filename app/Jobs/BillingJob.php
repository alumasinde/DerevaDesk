<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\BillingService;
use App\Services\SignupService;

/**
 * Issues the next month's invoices, reminds schools before the due date, suspends schools past the
 * grace period, and drops public sign-ups that were never confirmed.
 */
final class BillingJob implements Job
{
    public function __construct(
        private readonly BillingService $billing,
        private readonly SignupService $signups,
    ) {
    }

    public function name(): string
    {
        return 'billing';
    }

    public function interval(): int
    {
        return 3600;
    }

    public function run(): string
    {
        $today = $this->billing->today();
        $issued = $this->billing->issueDue($today);
        $reminded = $this->billing->remindDue($today);
        $suspended = $this->billing->suspendOverdue($today);
        $pruned = $this->signups->prune();
        return sprintf('%d invoices issued, %d reminders, %d schools suspended, %d old sign-ups cleared', $issued, $reminded, $suspended, $pruned);
    }
}

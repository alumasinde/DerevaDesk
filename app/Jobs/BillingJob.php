<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\BillingService;

/** Issues the next month's invoices, reminds schools before the due date, and suspends schools past the grace period. */
final class BillingJob implements Job
{
    public function __construct(
        private readonly BillingService $billing,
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
        return sprintf('%d invoices issued, %d reminders, %d schools suspended', $issued, $reminded, $suspended);
    }
}

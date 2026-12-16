<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Repositories\BillingCallbackRepository;
use App\Repositories\LookupRepository;
use App\Services\BillingPaymentService;

/** Places subscription payments to the platform's shortcode on invoices, and closes STK pushes nobody answered. */
final class BillingMatcherJob implements Job
{
    public function __construct(
        private readonly BillingPaymentService $payments,
        private readonly BillingCallbackRepository $callbacks,
        private readonly LookupRepository $lookups,
    ) {
    }

    public function name(): string
    {
        return 'billing_matcher';
    }

    public function interval(): int
    {
        return 60;
    }

    public function run(): string
    {
        $counts = $this->payments->processPending();
        $expired = $this->callbacks->expirePendingStkAcrossSchools(
            gmdate('Y-m-d H:i:s', time() - MpesaMatcherJob::STK_TIMEOUT_MINUTES * 60),
            $this->lookups->idFor('mpesa_stk_statuses', 'pending'),
            $this->lookups->idFor('mpesa_stk_statuses', 'failed'),
        );
        return sprintf('%d matched, %d to review, %d duplicate, %d other, %d STK timed out',
            $counts['matched'], $counts['review'], $counts['duplicate'], $counts['other'], $expired);
    }
}

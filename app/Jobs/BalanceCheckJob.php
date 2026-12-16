<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Repositories\EnrolmentRepository;
use Monolog\Logger;

/** Nightly check that stored balances match price, discount, payments and refunds. Logs, never changes money. */
final class BalanceCheckJob implements Job
{
    public function __construct(private readonly EnrolmentRepository $enrolments, private readonly Logger $logger)
    {
    }

    public function name(): string
    {
        return 'balance_check';
    }

    public function interval(): int
    {
        return 86400;
    }

    public function run(): string
    {
        $rows = $this->enrolments->mismatchedBalancesAcrossSchools();
        foreach ($rows as $row) {
            $this->logger->warning('Enrolment balance does not add up', $row);
        }
        return count($rows) . ' balances that do not add up';
    }
}

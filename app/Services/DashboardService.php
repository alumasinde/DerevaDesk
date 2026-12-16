<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Repositories\DashboardRepository;
use App\Repositories\PaymentRepository;
use App\Support\LocalTime;

/** Figures for the dashboard, limited to the branches the user can see. */
final class DashboardService
{
    public function __construct(
        private readonly DashboardRepository $dashboard,
        private readonly PaymentRepository $payments,
        private readonly Auth $auth,
        private readonly LocalTime $time,
    ) {
    }

    /** @return list<int>|null */
    public function scope(): ?array
    {
        return $this->auth->coversAllBranches('dashboard.view_all_branches') ? null : $this->auth->branchScope('dashboard.view');
    }

    /** @return array<string, mixed> */
    public function summary(): array
    {
        $scope = $this->scope();
        $today = $this->time->today();
        $money = $this->auth->can('payments.view');
        return [
            'collected_today' => $money ? $this->payments->totalBetween($scope, ...$this->time->dayRangeUtc($today, $today)) : null,
            'collected_month' => $money ? $this->payments->totalBetween($scope, ...$this->time->dayRangeUtc($this->time->monthStart(), $today)) : null,
            'balances_owed' => $money ? $this->dashboard->balancesOwed($scope) : null,
            'active_learners' => $this->dashboard->activeLearners($scope),
            'top_balances' => $money ? $this->dashboard->topBalances($scope) : [],
            'all_branches' => $scope === null,
        ];
    }
}

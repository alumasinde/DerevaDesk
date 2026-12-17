<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Repositories\AlertRepository;
use App\Repositories\BranchRepository;
use App\Repositories\DashboardRepository;
use App\Repositories\ApplicationRepository;
use App\Repositories\EnquiryRepository;
use App\Repositories\MpesaCallbackRepository;
use App\Repositories\ReportRepository;
use App\Support\LocalTime;
use App\Support\Money;

/**
 * Figures for the owner and branch manager dashboards, limited to the branches the user can
 * see and narrowed by the branch filter. Each block loads on its own.
 */
final class DashboardService
{
    public const BLOCKS = ['top', 'needs-action', 'today', 'trends', 'branches'];

    public function __construct(
        private readonly DashboardRepository $dashboard,
        private readonly ReportRepository $reports,
        private readonly ReportService $reportService,
        private readonly AlertRepository $alerts,
        private readonly MpesaCallbackRepository $callbacks,
        private readonly ApplicationRepository $applications,
        private readonly EnquiryRepository $enquiries,
        private readonly BranchRepository $branches,
        private readonly Auth $auth,
        private readonly LocalTime $time,
    ) {
    }

    /** Branches the user's dashboard covers. @return list<int>|null */
    public function scope(): ?array
    {
        return $this->auth->coversAllBranches('dashboard.view_all_branches') ? null : $this->auth->branchScope('dashboard.view');
    }

    /** @return list<int>|null */
    public function filtered(string $branch): ?array
    {
        return ReportService::narrow($this->scope(), $branch);
    }

    /** @return list<array{value: int, label: string}> */
    public function branchOptions(): array
    {
        return $this->branches->options($this->scope());
    }

    /** Which blocks this user gets. @return list<string> */
    public function blocks(): array
    {
        $blocks = ['top', 'needs-action'];
        if ($this->auth->canAny('lessons.view', 'vehicles.view')) {
            $blocks[] = 'today';
        }
        if ($this->auth->canAny('reports.collections_trend', 'reports.pass_rates')) {
            $blocks[] = 'trends';
        }
        if ($this->auth->can('dashboard.view_all_branches') && $this->scope() === null && count($this->branchOptions()) > 1) {
            $blocks[] = 'branches';
        }
        return $blocks;
    }

    /** @return array<string, mixed> */
    public function block(string $name, string $branch): array
    {
        $scope = $this->filtered($branch);
        return match ($name) {
            'top' => $this->top($scope),
            'needs-action' => $this->needsAction($scope),
            'today' => $this->today($scope),
            'trends' => $this->trends($scope),
            'branches' => $this->branchTable(),
            default => [],
        };
    }

    /** @param list<int>|null $scope @return array<string, mixed> */
    private function top(?array $scope): array
    {
        $today = $this->time->today();
        $money = $this->auth->can('payments.view');
        $monthStart = $this->time->monthStart();
        $lastMonthStart = (new \DateTimeImmutable($monthStart))->modify('-1 month')->format('Y-m-d');
        return [
            'money' => $money,
            'collected_today' => $money ? $this->reportService->collected($scope, $today, $today) : null,
            'collected_month' => $money ? $this->reportService->collected($scope, $monthStart, $today) : null,
            'collected_last_month' => $money ? $this->reportService->collected($scope, $lastMonthStart, LocalTime::addDays($monthStart, -1)) : null,
            'balances_owed' => $money ? $this->dashboard->balancesOwed($scope) : null,
            'active_learners' => $this->dashboard->activeLearners($scope),
        ];
    }

    /** @param list<int>|null $scope @return array<string, mixed> */
    private function needsAction(?array $scope): array
    {
        $alertScope = $this->auth->can('compliance.alerts_view') ? ReportService::intersect($this->auth->branchScope('compliance.alerts_view'), $scope) : [];
        return [
            'overdue' => $this->auth->can('payments.view') ? $this->reportService->overdueSummary($scope) : null,
            'unmatched' => $this->auth->can('mpesa.callbacks_view') && $scope === null ? $this->callbacks->needsReviewCount() : null,
            'alerts' => $alertScope === [] ? [] : $this->alerts->openVisible($alertScope, 8),
            'alert_count' => $alertScope === [] ? 0 : array_sum($this->alerts->openCountByBranch($alertScope)),
            'paid_apps' => $this->auth->can('applications.view') ? $this->applications->paidCounts($scope) : null,
            'awaiting_apps' => $this->auth->can('applications.view') ? $this->applications->awaitingCounts($scope) : null,
            'new_enquiries' => $this->auth->can('enquiries.view') ? $this->enquiries->newCount($scope) : null,
        ];
    }

    /** @param list<int>|null $scope @return array<string, mixed> */
    private function today(?array $scope): array
    {
        $today = $this->time->today();
        [$from, $to] = $this->time->dayRangeUtc($today, $today);
        $lessonScope = $this->auth->can('lessons.view') ? ReportService::intersect($this->auth->branchScope('lessons.view'), $scope) : [];
        $carScope = $this->auth->can('vehicles.view') ? ReportService::intersect($this->auth->branchScope('vehicles.view'), $scope) : [];
        $lessons = $lessonScope === [] ? [] : $this->reports->lessonsByBranch($lessonScope, $from, $to);
        $totals = ['booked' => 0, 'done' => 0, 'missed' => 0];
        foreach ($lessons as $row) {
            foreach ($totals as $k => $v) {
                $totals[$k] += $row[$k];
            }
        }
        return [
            'show_lessons' => $lessonScope !== [],
            'show_cars' => $carScope !== [],
            'lessons' => $lessons,
            'totals' => $totals,
            'off_road' => $carScope === [] ? [] : $this->reports->carsOffRoad($carScope),
        ];
    }

    /** @param list<int>|null $scope @return array<string, mixed> */
    private function trends(?array $scope): array
    {
        $trend = [];
        $max = 0;
        if ($this->auth->can('reports.collections_trend')) {
            $trend = $this->reportService->weeklyTrend(ReportService::intersect($this->auth->branchScope('reports.collections_trend'), $scope));
            foreach ($trend as $w) {
                $max = max($max, $w['cents'], 0);
            }
        }
        $maxEnrolments = $trend === [] ? 0 : max(array_column($trend, 'enrolments'));
        return [
            'trend' => $trend,
            'max_cents' => $max,
            'max_enrolments' => $maxEnrolments,
            'pass_rates' => $this->auth->can('reports.pass_rates') ? $this->reportService->passRates(ReportService::intersect($this->auth->branchScope('reports.pass_rates'), $scope)) : null,
        ];
    }

    /** One row per branch: collected this month, owed, lessons this week, open alerts. @return array<string, mixed> */
    private function branchTable(): array
    {
        if ($this->scope() !== null) {
            return ['rows' => []];
        }
        $today = $this->time->today();
        $money = $this->auth->can('payments.view');
        [$monthFrom, $monthTo] = $this->time->dayRangeUtc($this->time->monthStart(), $today);
        [$weekFrom, $weekTo] = $this->time->dayRangeUtc(LocalTime::weekStart($today), LocalTime::addDays(LocalTime::weekStart($today), 6));
        $byBranch = $this->reports->moneyByBranch(null, $monthFrom, $monthTo);
        $lessons = $this->reports->lessonsByBranch(null, $weekFrom, $weekTo);
        $alerts = $this->alerts->openCountByBranch(null);
        $rows = [];
        foreach ($this->branchOptions() as $b) {
            $id = $b['value'];
            $in = (int) Money::toCents($byBranch['in'][$id] ?? '0');
            $out = (int) Money::toCents($byBranch['out'][$id] ?? '0');
            $rows[] = [
                'id' => $id,
                'name' => $b['label'],
                'collected_month' => $money ? Money::toDecimal($in - $out) : null,
                'owed' => $money ? ($byBranch['owed'][$id] ?? '0.00') : null,
                'lessons_week' => ($lessons[$id]['booked'] ?? 0) + ($lessons[$id]['done'] ?? 0) + ($lessons[$id]['missed'] ?? 0),
                'alerts' => $alerts[$id] ?? 0,
            ];
        }
        return ['rows' => $rows, 'money' => $money, 'school_alerts' => $alerts[0] ?? 0];
    }
}

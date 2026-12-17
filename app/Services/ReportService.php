<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Repositories\ReportRepository;
use App\Support\LocalTime;
use App\Support\Money;
use DateTimeImmutable;

/**
 * Money, balances and lesson figures shared by the dashboards, the reports and their CSV files.
 * Rules: docs/13-compliance-and-reports.md.
 */
final class ReportService
{
    public function __construct(
        private readonly ReportRepository $reports,
        private readonly Auth $auth,
        private readonly LocalTime $time,
    ) {
    }

    /**
     * The branches a user sees with $permission, narrowed to one branch when $branch names
     * one of them. Null = all branches.
     *
     * @param list<int>|null $scope
     * @return list<int>|null
     */
    public static function narrow(?array $scope, string $branch): ?array
    {
        if (!ctype_digit($branch) || (int) $branch < 1) {
            return $scope;
        }
        $id = (int) $branch;
        return $scope === null || in_array($id, $scope, true) ? [$id] : $scope;
    }

    /**
     * Branches covered by both scopes. Null = all branches.
     *
     * @param list<int>|null $a
     * @param list<int>|null $b
     * @return list<int>|null
     */
    public static function intersect(?array $a, ?array $b): ?array
    {
        if ($a === null) {
            return $b;
        }
        if ($b === null) {
            return $a;
        }
        return array_values(array_intersect($a, $b));
    }

    /** @return list<int>|null */
    public function scope(string $permission, string $branch = ''): ?array
    {
        return self::narrow($this->auth->branchScope($permission), $branch);
    }

    /**
     * Money in less refunds out, between two local dates inclusive. Decimal string.
     *
     * @param list<int>|null $branchIds
     */
    public function collected(?array $branchIds, string $fromDate, string $toDate): string
    {
        [$from, $to] = $this->time->dayRangeUtc($fromDate, $toDate);
        $cents = (int) Money::toCents($this->reports->paymentsIn($branchIds, $from, $to)) - (int) Money::toCents($this->reports->refundsOut($branchIds, $from, $to));
        return Money::toDecimal($cents);
    }

    /**
     * The part of an enrolment's fee that was due by $today under its payment plan and is still unpaid, in cents.
     * Pay as you go has no due dates, so nothing is overdue.
     *
     * @param array<string, mixed> $e
     */
    public static function overdueCents(array $e, string $today): int
    {
        $net = (int) Money::toCents($e['price']) - (int) Money::toCents($e['discount']);
        $balance = (int) Money::toCents($e['balance']);
        if ($balance <= 0) {
            return 0;
        }
        $dueByToday = 0;
        foreach (ReminderService::schedule($e, $net) as $item) {
            if ($item['due_on'] <= $today) {
                $dueByToday = max($dueByToday, $item['cumulative']);
            }
        }
        $paid = $net - $balance;
        return max(0, min($dueByToday - $paid, $balance));
    }

    /**
     * Enrolments that owe money, each with its overdue part.
     *
     * @param list<int>|null $branchIds
     * @return list<array<string, mixed>>
     */
    public function owing(?array $branchIds, bool $overdueOnly = false): array
    {
        $today = $this->time->today();
        $rows = [];
        foreach ($this->reports->owing($branchIds) as $e) {
            $overdue = self::overdueCents($e, $today);
            if ($overdueOnly && $overdue === 0) {
                continue;
            }
            $rows[] = $e + ['overdue' => Money::toDecimal($overdue), 'is_overdue' => $overdue > 0];
        }
        return $rows;
    }

    /**
     * Count and total of overdue balances.
     *
     * @param list<int>|null $branchIds
     * @return array{count: int, total: string}
     */
    public function overdueSummary(?array $branchIds): array
    {
        $count = 0;
        $cents = 0;
        foreach ($this->owing($branchIds, true) as $row) {
            $count++;
            $cents += (int) Money::toCents($row['overdue']);
        }
        return ['count' => $count, 'total' => Money::toDecimal($cents)];
    }

    /**
     * One day's money: each payment and refund, totals by method and by branch, and the net.
     *
     * @param list<int>|null $branchIds
     * @return array<string, mixed>
     */
    public function dailyCash(?array $branchIds, string $date): array
    {
        [$from, $to] = $this->time->dayRangeUtc($date, $date);
        $payments = $this->reports->payments($branchIds, $from, $to);
        $refunds = $this->reports->refunds($branchIds, $from, $to);
        $byMethod = [];
        $byBranch = [];
        $in = 0;
        foreach ($payments as $p) {
            $cents = (int) Money::toCents($p['amount']);
            $in += $cents;
            $byMethod[$p['method_name']] = ($byMethod[$p['method_name']] ?? 0) + $cents;
            $byBranch[$p['branch_name']] = ($byBranch[$p['branch_name']] ?? ['in' => 0, 'out' => 0]);
            $byBranch[$p['branch_name']]['in'] += $cents;
        }
        $out = 0;
        foreach ($refunds as $r) {
            $cents = (int) Money::toCents($r['amount']);
            $out += $cents;
            $byBranch[$r['branch_name']] = ($byBranch[$r['branch_name']] ?? ['in' => 0, 'out' => 0]);
            $byBranch[$r['branch_name']]['out'] += $cents;
        }
        ksort($byBranch);
        return [
            'date' => $date,
            'payments' => $payments,
            'refunds' => $refunds,
            'by_method' => array_map(static fn (int $c): string => Money::toDecimal($c), $byMethod),
            'by_branch' => array_map(static fn (array $b): array => ['in' => Money::toDecimal($b['in']), 'out' => Money::toDecimal($b['out']), 'net' => Money::toDecimal($b['in'] - $b['out'])], $byBranch),
            'total_in' => Money::toDecimal($in),
            'total_out' => Money::toDecimal($out),
            'net' => Money::toDecimal($in - $out),
        ];
    }

    /**
     * Lessons per instructor between two local dates inclusive.
     *
     * @param list<int>|null $branchIds
     * @return list<array<string, mixed>>
     */
    public function lessonsPerInstructor(?array $branchIds, string $fromDate, string $toDate): array
    {
        [$from, $to] = $this->time->dayRangeUtc($fromDate, $toDate);
        return array_map(static fn (array $r): array => $r + ['hours_done' => round(((int) $r['minutes_done']) / 60, 1)], $this->reports->lessonsPerInstructor($branchIds, $from, $to));
    }

    /**
     * Collections and new enrolments for each of the last $weeks weeks (Monday to Sunday), oldest first.
     *
     * @param list<int>|null $branchIds
     * @return list<array{week_start: string, label: string, collected: string, cents: int, enrolments: int}>
     */
    public function weeklyTrend(?array $branchIds, int $weeks = 12): array
    {
        $today = $this->time->today();
        $first = LocalTime::addDays(LocalTime::weekStart($today), -7 * ($weeks - 1));
        [$from, $to] = $this->time->dayRangeUtc($first, $today);
        $perDay = $this->reports->perDay($branchIds, $from, $to, $this->time->offsetSeconds());
        $rows = [];
        for ($w = 0; $w < $weeks; $w++) {
            $start = LocalTime::addDays($first, 7 * $w);
            $cents = 0;
            $enrolments = 0;
            for ($d = 0; $d < 7; $d++) {
                $day = LocalTime::addDays($start, $d);
                $cents += (int) Money::toCents($perDay['in'][$day] ?? '0') - (int) Money::toCents($perDay['out'][$day] ?? '0');
                $enrolments += $perDay['enrolments'][$day] ?? 0;
            }
            $rows[] = [
                'week_start' => $start,
                'label' => (new DateTimeImmutable($start))->format('j M'),
                'collected' => Money::toDecimal($cents),
                'cents' => $cents,
                'enrolments' => $enrolments,
            ];
        }
        return $rows;
    }

    /**
     * Lessons planned vs done per type for each enrolment; the per-learner
     * record an NTSA inspection asks for.
     *
     * @param list<int>|null $branchIds
     * @return array{types: list<array{id: int, name: string}>, rows: list<array<string, mixed>>}
     */
    public function lessonProgress(?array $branchIds): array
    {
        return $this->reports->lessonProgress($branchIds, gmdate('Y-m-d H:i:s'));
    }

    /**
     * Pass rate per instructor.
     *
     * @param list<int>|null $branchIds
     * @return list<array<string, mixed>>
     */
    public function passRates(?array $branchIds): array
    {
        return array_map(static function (array $r): array {
            $total = (int) $r['passed'] + (int) $r['failed'];
            return $r + ['total' => $total, 'rate' => $total > 0 ? (int) round(100 * (int) $r['passed'] / $total) : 0];
        }, $this->reports->passRates($branchIds));
    }
}

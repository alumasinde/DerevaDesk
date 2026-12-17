<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\BranchRepository;
use App\Services\ExportService;
use App\Services\ReportService;
use App\Support\LocalTime;
use App\Support\Money;
use App\Support\PersonName;
use App\Support\Phone;

/**
 * Daily cash, balances owed and lessons per instructor. Each report downloads as CSV with
 * ?format=csv for users who also hold reports.export. Rules: docs/13-compliance-and-reports.md.
 */
final class ReportController
{
    /** Longest range the lessons report covers in one go. */
    private const MAX_RANGE_DAYS = 366;

    public function __construct(
        private readonly Page $page,
        private readonly Auth $auth,
        private readonly ReportService $reports,
        private readonly ExportService $exports,
        private readonly BranchRepository $branches,
        private readonly LocalTime $time,
    ) {
    }

    public function index(Request $request): Response
    {
        return $this->page->render('reports/index.twig', ['nav' => 'reports']);
    }

    public function cash(Request $request): Response
    {
        $date = self::date($request->string('date')) ?? $this->time->today();
        $scope = $this->scope('reports.cash_daily', $request);
        $report = $this->reports->dailyCash($scope, $date);
        if ($this->wantsCsv($request)) {
            $rows = [];
            foreach ($report['payments'] as $p) {
                $rows[] = ['Payment', $this->time->fromUtc((string) $p['paid_at']), $p['receipt_no'], $p['learner_no'], PersonName::fromRow($p), $p['method_name'], $p['branch_name'], $p['amount']];
            }
            foreach ($report['refunds'] as $r) {
                $rows[] = ['Refund', $this->time->fromUtc((string) $r['refunded_at']), $r['receipt_no'], $r['learner_no'], PersonName::fromRow($r), $r['method_name'], $r['branch_name'], Money::toDecimal(-(int) Money::toCents($r['amount']))];
            }
            $rows[] = ['Net', $date, null, null, null, null, null, $report['net']];
            return $this->exports->report('cash', ['Type', 'Time', 'Receipt', 'Learner no', 'Learner', 'Method', 'Branch', 'Amount'], $rows, ['date' => $date]);
        }
        return $this->page->render('reports/cash.twig', [
            'report' => $report,
            'date' => $date,
            'previous' => LocalTime::addDays($date, -1),
            'next' => $date < $this->time->today() ? LocalTime::addDays($date, 1) : null,
            'branchOptions' => $this->branches->options($this->auth->branchScope('reports.cash_daily')),
            'branchName' => $this->branchName($scope, $request),
            'nav' => 'reports',
        ], ['report' => 'reports/_cash.twig']);
    }

    public function balances(Request $request): Response
    {
        $overdue = $request->string('overdue') === '1';
        $scope = $this->scope('reports.balances', $request);
        $rows = $this->reports->owing($scope, $overdue);
        usort($rows, static fn (array $a, array $b): int => [(int) Money::toCents($b['overdue']), (int) Money::toCents($b['balance'])] <=> [(int) Money::toCents($a['overdue']), (int) Money::toCents($a['balance'])]);
        $contact = $this->auth->can('learners.view_contact');
        $total = 0;
        $overdueTotal = 0;
        foreach ($rows as $row) {
            $total += (int) Money::toCents($row['balance']);
            $overdueTotal += (int) Money::toCents($row['overdue']);
        }
        if ($this->wantsCsv($request)) {
            $header = ['Learner no', 'Learner'];
            if ($contact) {
                $header[] = 'Phone';
            }
            array_push($header, 'Course', 'Branch', 'Plan', 'Fee', 'Balance', 'Overdue', 'Last paid');
            $out = [];
            foreach ($rows as $r) {
                $line = [$r['learner_no'], PersonName::fromRow($r)];
                if ($contact) {
                    $line[] = Phone::format($r['phone']);
                }
                array_push(
                    $line,
                    $r['course_name'],
                    $r['branch_name'],
                    $r['plan_code'] ?? null,
                    Money::toDecimal((int) Money::toCents($r['price']) - (int) Money::toCents($r['discount'])),
                    $r['balance'],
                    $r['overdue'],
                    $r['last_paid_at'] === null ? null : $this->time->fromUtc((string) $r['last_paid_at'], 'Y-m-d'),
                );
                $out[] = $line;
            }
            return $this->exports->report($overdue ? 'balances_overdue' : 'balances', $header, $out, ['contact' => $contact]);
        }
        return $this->page->render('reports/balances.twig', [
            'rows' => $rows,
            'overdue' => $overdue,
            'total' => Money::toDecimal($total),
            'overdueTotal' => Money::toDecimal($overdueTotal),
            'contact' => $contact,
            'branchOptions' => $this->branches->options($this->auth->branchScope('reports.balances')),
            'branchName' => $this->branchName($scope, $request),
            'nav' => 'reports',
        ], ['report' => 'reports/_balances.twig']);
    }

    public function lessons(Request $request): Response
    {
        $today = $this->time->today();
        $from = self::date($request->string('from')) ?? substr($today, 0, 8) . '01';
        $to = self::date($request->string('to')) ?? $today;
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        if ($from < LocalTime::addDays($to, -(self::MAX_RANGE_DAYS - 1))) {
            $from = LocalTime::addDays($to, -(self::MAX_RANGE_DAYS - 1));
        }
        $scope = $this->scope('reports.lessons_per_instructor', $request);
        $rows = $this->reports->lessonsPerInstructor($scope, $from, $to);
        if ($this->wantsCsv($request)) {
            $out = array_map(static fn (array $r): array => [PersonName::fromRow($r), $r['branch_name'], (int) $r['booked'], (int) $r['done'], (int) $r['missed'], (int) $r['cancelled'], $r['hours_done']], $rows);
            return $this->exports->report('lessons', ['Instructor', 'Branch', 'Booked', 'Done', 'Missed', 'Cancelled', 'Hours done'], $out, ['from' => $from, 'to' => $to]);
        }
        $totals = ['booked' => 0, 'done' => 0, 'missed' => 0, 'cancelled' => 0, 'hours_done' => 0.0];
        foreach ($rows as $r) {
            foreach (['booked', 'done', 'missed', 'cancelled'] as $k) {
                $totals[$k] += (int) $r[$k];
            }
            $totals['hours_done'] += (float) $r['hours_done'];
        }
        return $this->page->render('reports/lessons.twig', [
            'rows' => $rows,
            'totals' => $totals,
            'from' => $from,
            'to' => $to,
            'branchOptions' => $this->branches->options($this->auth->branchScope('reports.lessons_per_instructor')),
            'branchName' => $this->branchName($scope, $request),
            'nav' => 'reports',
        ], ['report' => 'reports/_lessons.twig']);
    }

    public function progress(Request $request): Response
    {
        $scope = $this->scope('reports.lesson_progress', $request);
        $report = $this->reports->lessonProgress($scope);
        if ($this->wantsCsv($request)) {
            $header = ['Learner no', 'Learner', 'Course', 'Branch'];
            foreach ($report['types'] as $t) {
                $header[] = $t['name'] . ' (planned)';
                $header[] = $t['name'] . ' (done)';
            }
            array_push($header, 'Extra lessons', 'Last lesson', 'Last instructor', 'Next lesson');
            $out = [];
            foreach ($report['rows'] as $r) {
                $line = [$r['learner_no'], PersonName::fromRow($r), $r['course_name'], $r['branch_name']];
                $extras = 0;
                foreach ($report['types'] as $t) {
                    $cell = $r['types'][(int) $t['id']] ?? ['planned' => 0, 'done' => 0, 'extra' => 0];
                    $extras += $cell['extra'];
                    $line[] = $cell['planned'];
                    $line[] = $cell['done'];
                }
                $line[] = $extras;
                $line[] = $r['last_done_at'] === null ? null : $this->time->fromUtc((string) $r['last_done_at'], 'Y-m-d');
                $line[] = $r['last_instructor'];
                $line[] = $r['next_at'] === null ? null : $this->time->fromUtc((string) $r['next_at'], 'Y-m-d H:i');
                $out[] = $line;
            }
            return $this->exports->report('lesson_progress', $header, $out, []);
        }
        return $this->page->render('reports/progress.twig', [
            'report' => $report,
            'branchOptions' => $this->branches->options($this->auth->branchScope('reports.lesson_progress')),
            'branchName' => $this->branchName($scope, $request),
            'nav' => 'reports',
        ], ['report' => 'reports/_progress.twig']);
    }

    /**
     * Branches for $permission, narrowed by ?branch. A CSV also needs reports.export in those branches.
     *
     * @return list<int>|null
     */
    private function scope(string $permission, Request $request): ?array
    {
        $scope = $this->reports->scope($permission, $request->string('branch'));
        if ($this->wantsCsv($request)) {
            $scope = ReportService::intersect($scope, $this->auth->branchScope('reports.export'));
        }
        return $scope;
    }

    private function wantsCsv(Request $request): bool
    {
        if ($request->string('format') !== 'csv') {
            return false;
        }
        $this->auth->require('reports.export');
        return true;
    }

    /** @param list<int>|null $scope */
    private function branchName(?array $scope, Request $request): ?string
    {
        $branch = $request->string('branch');
        if ($scope === null || count($scope) !== 1 || !ctype_digit($branch) || (int) $branch !== $scope[0]) {
            return null;
        }
        foreach ($this->branches->options([$scope[0]]) as $option) {
            return (string) $option['label'];
        }
        return null;
    }

    private static function date(string $value): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        return $value;
    }
}

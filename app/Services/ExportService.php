<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Config;
use App\Core\Response;
use App\Core\TenantContext;
use App\Repositories\LearnerRepository;
use App\Repositories\PaymentRepository;
use App\Support\Csv;
use App\Support\LocalTime;
use App\Support\PersonName;
use App\Support\Phone;

/**
 * CSV downloads of learners, payments and the reports. Each one is written to the audit trail
 * with what was exported and how many rows. Rules: docs/13-compliance-and-reports.md.
 */
final class ExportService
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Config $config,
        private readonly TenantContext $tenant,
        private readonly LocalTime $time,
        private readonly AuditService $audit,
        private readonly LearnerRepository $learners,
        private readonly PaymentRepository $payments,
    ) {
    }

    /** Most rows one file holds, from EXPORT_MAX_ROWS. */
    public function maxRows(): int
    {
        return max(100, min(1_000_000, $this->config->int('EXPORT_MAX_ROWS', 50000)));
    }

    /**
     * Learners matching the list filters. Phone and email only with learners.view_contact,
     * ID number and date of birth only with learners.view_id_number, balance only with payments.view.
     *
     * @param list<int>|null $scope
     */
    public function learners(?array $scope, string $search, ?int $branchId, string $balance, bool $deleted): Response
    {
        $contact = $this->auth->can('learners.view_contact');
        $idNumber = $this->auth->can('learners.view_id_number');
        $money = $this->auth->can('payments.view');
        $header = ['Learner no', 'First name', 'Middle name', 'Last name', 'Branch', 'Gender'];
        if ($contact) {
            array_push($header, 'Phone', 'Email');
        }
        if ($idNumber) {
            array_push($header, 'ID type', 'ID number', 'Date of birth');
        }
        array_push($header, 'Provisional licence', 'Provisional expires');
        if ($money) {
            $header[] = 'Balance';
        }
        $header[] = 'Joined';
        $rows = [];
        foreach ($this->learners->export($scope, $search, $branchId, $balance, $deleted, $this->maxRows()) as $l) {
            $row = [$l['learner_no'], $l['first_name'], $l['middle_name'], $l['last_name'], $l['branch_name'], $l['gender_name']];
            if ($contact) {
                array_push($row, Phone::format($l['phone']), $l['email']);
            }
            if ($idNumber) {
                array_push($row, $l['id_document_type_name'], $l['id_number'], $l['date_of_birth']);
            }
            array_push($row, $l['provisional_licence_no'], $l['provisional_expires_on']);
            if ($money) {
                $row[] = $l['balance'];
            }
            $row[] = $this->time->fromUtc((string) $l['created_at'], 'Y-m-d');
            $rows[] = $row;
        }
        return $this->download('learners', $header, $rows, ['contact' => $contact, 'id_number' => $idNumber]);
    }

    /**
     * Payments matching the list filters.
     *
     * @param list<int>|null $scope
     * @param array<string, mixed> $filters
     */
    public function payments(?array $scope, array $filters): Response
    {
        $header = ['Receipt', 'Paid at', 'Amount', 'Method', 'Status', 'Reference', 'M-Pesa receipt', 'Learner no', 'Learner', 'Course', 'Branch', 'Recorded by'];
        $rows = [];
        foreach ($this->payments->export($scope, $filters, $this->maxRows()) as $p) {
            $rows[] = [
                $p['receipt_no'],
                $this->time->fromUtc((string) $p['paid_at']),
                $p['amount'],
                $p['method_name'],
                $p['status_name'],
                $p['reference'] ?? null,
                $p['mpesa_receipt'] ?? null,
                $p['learner_no'],
                PersonName::fromRow($p),
                $p['course_name'],
                $p['branch_name'],
                PersonName::shortFromRow($p, 'recorded_'),
            ];
        }
        return $this->download('payments', $header, $rows);
    }

    /**
     * One report table as a CSV.
     *
     * @param list<string> $header
     * @param list<list<scalar|null>> $rows
     * @param array<string, mixed> $details
     */
    public function report(string $name, array $header, array $rows, array $details = []): Response
    {
        return $this->download('report_' . $name, $header, $rows, $details);
    }

    /**
     * @param list<string> $header
     * @param list<list<scalar|null>> $rows
     * @param array<string, mixed> $details
     */
    private function download(string $what, array $header, array $rows, array $details = []): Response
    {
        $this->audit->record('export', $what, null, ['rows' => count($rows), 'capped' => count($rows) >= $this->maxRows()] + $details);
        $filename = Csv::filename($this->tenant->slug() . '-' . str_replace('_', '-', $what) . '-' . $this->time->today());
        return Response::csv(Csv::build($header, $rows), $filename);
    }
}

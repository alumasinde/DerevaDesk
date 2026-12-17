<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\Paginator;

/**
 * Subscription invoices, their lines and payments, and the SMS credit ledger.
 * A school reads its own through the tenant methods; the billing job and the
 * platform portal use the methods named AcrossSchools.
 */
final class InvoiceRepository extends TenantRepository
{
    private const SELECT = 'SELECT i.*, ist.code AS status_code, ist.name AS status_name, p.name AS plan_name,
               s.name AS school_name, s.slug AS school_slug
          FROM invoices i
          JOIN invoice_statuses ist ON ist.id = i.invoice_status_id
          JOIN plans p ON p.id = i.plan_id
          JOIN schools s ON s.id = i.school_id';

    /** The current school's invoices, newest first. */
    public function listOwn(int $page): Paginator
    {
        return $this->paginate(
            self::SELECT . ' WHERE i.school_id = ? AND i.deleted_at IS NULL ORDER BY i.period_start DESC, i.id DESC',
            'SELECT COUNT(*) FROM invoices WHERE school_id = ? AND deleted_at IS NULL',
            [$this->schoolId()],
            $page,
        );
    }

    /** @return array<string, mixed>|null */
    public function findOwn(int $id): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE i.id = ? AND i.school_id = ? AND i.deleted_at IS NULL', [$id, $this->schoolId()]);
    }

    /** @return list<array<string, mixed>> the current school's open invoices, oldest first */
    public function openOwn(): array
    {
        return $this->db->all(self::SELECT . " WHERE i.school_id = ? AND ist.code = 'open' AND i.deleted_at IS NULL ORDER BY i.due_on, i.id", [$this->schoolId()]);
    }

    /** @return array<string, mixed>|null */
    public function findAcrossSchools(int $id): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE i.id = ? AND i.deleted_at IS NULL', [$id]);
    }

    /** @return array<string, mixed>|null */
    public function findByNumberAcrossSchools(string $invoiceNo): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE i.invoice_no = ? AND i.deleted_at IS NULL', [$invoiceNo]);
    }

    /** @return list<array<string, mixed>> a school's open invoices, oldest first */
    public function openForSchoolAcrossSchools(int $schoolId): array
    {
        return $this->db->all(self::SELECT . " WHERE i.school_id = ? AND ist.code = 'open' AND i.deleted_at IS NULL ORDER BY i.due_on, i.id", [$schoolId]);
    }

    /** @param array{status?: int|null, school?: int|null, q?: string} $filters */
    public function listAcrossSchools(array $filters, int $page): Paginator
    {
        $where = ' WHERE i.deleted_at IS NULL';
        $params = [];
        if (!empty($filters['status'])) {
            $where .= ' AND i.invoice_status_id = ?';
            $params[] = (int) $filters['status'];
        }
        if (!empty($filters['school'])) {
            $where .= ' AND i.school_id = ?';
            $params[] = (int) $filters['school'];
        }
        if (($filters['q'] ?? '') !== '') {
            $where .= ' AND (i.invoice_no LIKE ? OR s.name LIKE ?)';
            $params[] = self::like($filters['q']);
            $params[] = self::like($filters['q']);
        }
        return $this->paginate(
            self::SELECT . $where . ' ORDER BY i.issued_at DESC, i.id DESC',
            'SELECT COUNT(*) FROM invoices i JOIN schools s ON s.id = i.school_id' . $where,
            $params,
            $page,
        );
    }

    /** A non-void invoice already covers the period that starts on this day. */
    public function periodBilledAcrossSchools(int $schoolId, string $periodStart): bool
    {
        return $this->db->value(
            "SELECT 1 FROM invoices i JOIN invoice_statuses ist ON ist.id = i.invoice_status_id
              WHERE i.school_id = ? AND i.period_start = ? AND ist.code <> 'void' AND i.deleted_at IS NULL",
            [$schoolId, $periodStart],
        ) !== null;
    }

    /** Where the last non-void invoice's SMS count stopped, or null before the first invoice. */
    public function lastSmsToAcrossSchools(int $schoolId): ?string
    {
        $value = $this->db->value(
            "SELECT MAX(i.sms_to) FROM invoices i JOIN invoice_statuses ist ON ist.id = i.invoice_status_id
              WHERE i.school_id = ? AND ist.code <> 'void' AND i.deleted_at IS NULL",
            [$schoolId],
        );
        return $value === null ? null : (string) $value;
    }

    /** @return list<array<string, mixed>> open invoices due on or before the day, with their school's status */
    public function openDueByAcrossSchools(string $day): array
    {
        return $this->db->all(
            str_replace(' FROM invoices i', ', ss.code AS school_status_code FROM invoices i', self::SELECT) . "
              JOIN school_statuses ss ON ss.id = s.school_status_id
             WHERE ist.code = 'open' AND i.due_on <= ? AND i.deleted_at IS NULL AND s.deleted_at IS NULL ORDER BY i.due_on, i.id",
            [$day],
        );
    }

    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        return $this->insert('invoices', $values);
    }

    /** @param array<string, mixed> $values */
    public function updateAcrossSchools(int $id, array $values): void
    {
        $this->updateWhere('invoices', $values, ['id' => $id]);
    }

    /** @param array<string, mixed> $values */
    public function addLine(array $values): void
    {
        $this->insert('invoice_lines', $values);
    }

    /** @return list<array<string, mixed>> */
    public function lines(int $invoiceId): array
    {
        return $this->db->all(
            'SELECT l.*, t.code AS type_code FROM invoice_lines l JOIN invoice_line_types t ON t.id = l.invoice_line_type_id WHERE l.invoice_id = ? ORDER BY l.id',
            [$invoiceId],
        );
    }

    /** @return list<array<string, mixed>> */
    public function payments(int $invoiceId): array
    {
        return $this->db->all(
            'SELECT ip.*, pm.name AS method_name, u.first_name AS by_first_name, u.middle_name AS by_middle_name, u.last_name AS by_last_name
               FROM invoice_payments ip
               JOIN payment_methods pm ON pm.id = ip.payment_method_id
               LEFT JOIN users u ON u.id = ip.recorded_by_user_id
              WHERE ip.invoice_id = ? ORDER BY ip.paid_at, ip.id',
            [$invoiceId],
        );
    }

    /** @param array<string, mixed> $values */
    public function addPayment(array $values): int
    {
        return $this->insert('invoice_payments', $values);
    }

    public function receiptUsedAcrossSchools(string $receipt): bool
    {
        return $this->db->value('SELECT 1 FROM invoice_payments WHERE mpesa_receipt = ?', [$receipt]) !== null;
    }

    /** What the school's SMS cost the platform in the window, leaving out billing messages from the platform itself. */
    public function smsCostAcrossSchools(int $schoolId, string $from, string $to): string
    {
        return (string) ($this->db->value(
            "SELECT ROUND(COALESCE(SUM(l.cost), 0), 2) FROM sms_log l
               JOIN sms_statuses ss ON ss.id = l.sms_status_id
               JOIN sms_types st ON st.id = l.sms_type_id
              WHERE l.school_id = ? AND l.created_at >= ? AND l.created_at < ?
                AND ss.code IN ('sent', 'delivered') AND st.code <> 'billing' AND l.deleted_at IS NULL",
            [$schoolId, $from, $to],
        ) ?? '0');
    }

    public function smsCountAcrossSchools(int $schoolId, string $from, string $to): int
    {
        return (int) $this->db->value(
            "SELECT COALESCE(SUM(l.segments), 0) FROM sms_log l
               JOIN sms_statuses ss ON ss.id = l.sms_status_id
               JOIN sms_types st ON st.id = l.sms_type_id
              WHERE l.school_id = ? AND l.created_at >= ? AND l.created_at < ?
                AND ss.code IN ('sent', 'delivered') AND st.code <> 'billing' AND l.deleted_at IS NULL",
            [$schoolId, $from, $to],
        );
    }

    public function creditBalanceAcrossSchools(int $schoolId): string
    {
        return (string) ($this->db->value('SELECT COALESCE(SUM(amount), 0) FROM sms_credit_entries WHERE school_id = ?', [$schoolId]) ?? '0');
    }

    /** @param array<string, mixed> $values */
    public function addCredit(array $values): int
    {
        return $this->insert('sms_credit_entries', $values);
    }

    /** Credit from overpayments (account_credit_entries), in shillings. */
    public function accountCreditBalanceAcrossSchools(int $schoolId): string
    {
        return (string) ($this->db->value('SELECT COALESCE(SUM(amount), 0) FROM account_credit_entries WHERE school_id = ?', [$schoolId]) ?? '0');
    }

    /** @param array<string, mixed> $values */
    public function addAccountCredit(array $values): int
    {
        return $this->insert('account_credit_entries', $values);
    }

    /** @return list<array<string, mixed>> */
    public function accountCreditEntriesAcrossSchools(int $schoolId, int $limit = 50): array
    {
        return $this->db->all(
            'SELECT c.*, i.invoice_no
               FROM account_credit_entries c
               LEFT JOIN invoices i ON i.id = c.invoice_id
              WHERE c.school_id = ? ORDER BY c.created_at DESC, c.id DESC LIMIT ' . max(1, $limit),
            [$schoolId],
        );
    }

    /** @return list<array<string, mixed>> */
    public function creditEntriesAcrossSchools(int $schoolId, int $limit = 50): array
    {
        return $this->db->all(
            'SELECT c.*, i.invoice_no, u.first_name AS by_first_name, u.middle_name AS by_middle_name, u.last_name AS by_last_name
               FROM sms_credit_entries c
               LEFT JOIN invoices i ON i.id = c.invoice_id
               LEFT JOIN users u ON u.id = c.created_by_user_id
              WHERE c.school_id = ? ORDER BY c.created_at DESC, c.id DESC LIMIT ' . max(1, $limit),
            [$schoolId],
        );
    }

    /** Totals for the platform overview. @return array{open_count: int, open_total: string, overdue_count: int} */
    public function summaryAcrossSchools(string $today): array
    {
        $row = $this->db->one(
            "SELECT COUNT(*) AS open_count, COALESCE(SUM(i.total - i.amount_paid), 0) AS open_total,
                    COALESCE(SUM(CASE WHEN i.due_on < ? THEN 1 ELSE 0 END), 0) AS overdue_count
               FROM invoices i JOIN invoice_statuses ist ON ist.id = i.invoice_status_id
              WHERE ist.code = 'open' AND i.deleted_at IS NULL",
            [$today],
        ) ?? [];
        return ['open_count' => (int) ($row['open_count'] ?? 0), 'open_total' => (string) ($row['open_total'] ?? '0'), 'overdue_count' => (int) ($row['overdue_count'] ?? 0)];
    }

    /** Money received in a UTC window, for the platform overview. */
    public function collectedAcrossSchools(string $from, string $to): string
    {
        return (string) ($this->db->value('SELECT COALESCE(SUM(amount), 0) FROM invoice_payments WHERE paid_at >= ? AND paid_at < ?', [$from, $to]) ?? '0');
    }
}

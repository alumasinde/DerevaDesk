<?php

declare(strict_types=1);

namespace App\Repositories;

use InvalidArgumentException;

/**
 * System-wide lookup tables (no school_id). Code refers to values by `code`;
 * ids are resolved once per request and cached here.
 */
final class LookupRepository extends Repository
{
    public const TABLES = [
        'school_statuses', 'licence_classes', 'genders', 'id_document_types', 'enrolment_statuses',
        'payment_plan_types', 'payment_methods', 'payment_statuses', 'match_methods', 'test_results',
        'audit_actions', 'plans', 'permission_modules',
        'mpesa_environments', 'mpesa_shortcode_types', 'mpesa_callback_types', 'mpesa_stk_statuses',
        'refund_methods', 'sms_statuses', 'sms_types', 'lesson_types', 'lesson_statuses', 'alert_types',
        'invoice_statuses', 'invoice_line_types', 'status_components', 'status_levels', 'status_incident_states',
        'legal_document_types', 'guardian_relationships', 'next_of_kin_relationships',
        'payment_fee_types', 'incident_severities',
        'online_application_statuses', 'online_enquiry_statuses',
    ];

    /** @var array<string, list<array<string, mixed>>> */
    private array $cache = [];

    /** @return list<array<string, mixed>> active and inactive rows, in display order */
    public function all(string $table): array
    {
        if (!in_array($table, self::TABLES, true)) {
            throw new InvalidArgumentException("{$table} is not a lookup table.");
        }
        return $this->cache[$table] ??= $this->db->all("SELECT * FROM {$table} WHERE deleted_at IS NULL ORDER BY sort_order, name");
    }

    public function idFor(string $table, string $code): int
    {
        foreach ($this->all($table) as $row) {
            if ($row['code'] === $code) {
                return (int) $row['id'];
            }
        }
        throw new InvalidArgumentException("Unknown {$table} code {$code}; run bin/seed.");
    }

    public function codeFor(string $table, ?int $id): ?string
    {
        foreach ($this->all($table) as $row) {
            if ((int) $row['id'] === $id) {
                return (string) $row['code'];
            }
        }
        return null;
    }

    /** True when the id is an active value of the table. */
    public function isActiveId(string $table, mixed $id): bool
    {
        foreach ($this->all($table) as $row) {
            if ((string) $row['id'] === (string) $id && (int) $row['is_active'] === 1) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, mixed>|null one value of a lookup table */
    public function find(string $table, int $id): ?array
    {
        foreach ($this->all($table) as $row) {
            if ((int) $row['id'] === $id) {
                return $row;
            }
        }
        return null;
    }

    public function codeTaken(string $table, string $code): bool
    {
        $this->all($table);
        return $this->db->value("SELECT 1 FROM {$table} WHERE code = ?", [$code]) !== null;
    }

    /** Adds a value at the end of the list (platform portal). @param array<string, mixed> $values */
    public function add(string $table, array $values): int
    {
        $this->all($table);
        $order = (int) $this->db->value("SELECT COALESCE(MAX(sort_order), 0) FROM {$table}") + 10;
        unset($this->cache[$table]);
        return $this->insert($table, $values + ['sort_order' => $order, 'is_active' => 1]);
    }

    /** Renames, reorders or switches a value on or off (platform portal). @param array<string, mixed> $values */
    public function change(string $table, int $id, array $values): void
    {
        $this->all($table);
        unset($this->cache[$table]);
        $this->updateWhere($table, $values, ['id' => $id]);
    }

    /** @return list<array{value: int, label: string}> active values for a select */
    public function options(string $table): array
    {
        $options = [];
        foreach ($this->all($table) as $row) {
            if ((int) $row['is_active'] === 1) {
                $options[] = ['value' => (int) $row['id'], 'label' => (string) $row['name']];
            }
        }
        return $options;
    }
}

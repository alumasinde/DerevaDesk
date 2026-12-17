<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\Paginator;

/** Online applications from the public school page. */
final class ApplicationRepository extends TenantRepository
{
    private const SELECT = "SELECT a.*, c.name AS course_name, c.price AS course_price, lc.code AS class_code, b.name AS branch_name,
               s.code AS status_code, s.name AS status_name,
               CONCAT_WS(' ', d.first_name, d.last_name) AS decided_by_name, l.learner_no
          FROM online_applications a
          JOIN courses c ON c.id = a.course_id
          JOIN licence_classes lc ON lc.id = c.licence_class_id
          JOIN branches b ON b.id = a.branch_id
          JOIN online_application_statuses s ON s.id = a.online_application_status_id
          LEFT JOIN users d ON d.id = a.decided_by_user_id
          LEFT JOIN learners l ON l.id = a.learner_id";

    /** @param list<int>|null $branchIds */
    public function list(?array $branchIds, ?string $statusCode, string $search, int $page): Paginator
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'a.branch_id');
        $where = 'a.school_id = ? AND a.deleted_at IS NULL' . $branchSql;
        $params = [$this->schoolId(), ...$branchParams];
        if ($statusCode !== null) {
            $where .= ' AND s.code = ?';
            $params[] = $statusCode;
        }
        if ($search !== '') {
            $where .= ' AND (a.application_number LIKE ? OR a.first_name LIKE ? OR a.last_name LIKE ? OR a.phone LIKE ?)';
            $like = self::like($search);
            array_push($params, $like, $like, $like, $like);
        }
        return $this->paginate(
            self::SELECT . " WHERE {$where} ORDER BY (s.code = 'paid') DESC, a.created_at DESC",
            "SELECT COUNT(*) FROM online_applications a JOIN online_application_statuses s ON s.id = a.online_application_status_id WHERE {$where}",
            $params,
            $page,
        );
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE a.id = ? AND a.school_id = ? AND a.deleted_at IS NULL', [$id, $this->schoolId()]);
    }

    /** The application behind a number typed by a visitor (e.g. "APP000123"). @return array<string, mixed>|null */
    public function findByNumber(string $number): ?array
    {
        $number = strtoupper(preg_replace('/[\s\-]+/', '', $number) ?? '');
        if (preg_match('/^APP0*(\d{1,7})$/', $number, $m) === 1) {
            $number = 'APP' . str_pad($m[1], 6, '0', STR_PAD_LEFT);
        }
        return $this->find((int) $this->db->value(
            'SELECT id FROM online_applications WHERE school_id = ? AND application_number = ? AND deleted_at IS NULL',
            [$this->schoolId(), $number],
        ));
    }

    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        return $this->insert('online_applications', ['school_id' => $this->schoolId()] + $values);
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $this->updateWhere('online_applications', $values, ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    /** @param array<string, mixed> $values */
    public function updateAcrossSchools(int $id, array $values): void
    {
        $this->updateWhere('online_applications', $values, ['id' => $id]);
    }

    /** Applications still waiting for a deposit that have run out of time. @return list<array<string, mixed>> */
    public function dueToExpire(string $now): array
    {
        return $this->db->all(
            "SELECT a.* FROM online_applications a JOIN online_application_statuses s ON s.id = a.online_application_status_id
              WHERE a.school_id = ? AND a.deleted_at IS NULL AND s.code = 'awaiting_deposit' AND a.expires_at <= ?",
            [$this->schoolId(), $now],
        );
    }

    /** Paid applications per branch, for the dashboard's needs-action block. @param list<int>|null $branchIds */
    public function paidCounts(?array $branchIds): int
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'a.branch_id');
        return (int) $this->db->value(
            "SELECT COUNT(*) FROM online_applications a JOIN online_application_statuses s ON s.id = a.online_application_status_id
              WHERE a.school_id = ? AND a.deleted_at IS NULL AND s.code = 'paid'{$branchSql}",
            [$this->schoolId(), ...$branchParams],
        );
    }

    /** Applications still waiting for their deposit, for the dashboard's needs-action block. @param list<int>|null $branchIds */
    public function awaitingCounts(?array $branchIds): int
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'a.branch_id');
        return (int) $this->db->value(
            "SELECT COUNT(*) FROM online_applications a JOIN online_application_statuses s ON s.id = a.online_application_status_id
              WHERE a.school_id = ? AND a.deleted_at IS NULL AND s.code = 'awaiting_deposit'{$branchSql}",
            [$this->schoolId(), ...$branchParams],
        );
    }

    /** Learners whose phone or ID matches the application, for the duplicate flag on review. @return list<array<string, mixed>> */
    public function possibleLearners(int $applicationId): array
    {
        $app = $this->db->one('SELECT phone, id_number FROM online_applications WHERE id = ? AND school_id = ?', [$applicationId, $this->schoolId()]);
        if ($app === null) {
            return [];
        }
        $rows = $this->db->all(
            'SELECT id, learner_no, first_name, middle_name, last_name, phone, id_number FROM learners
              WHERE school_id = ? AND deleted_at IS NULL AND (phone = ? OR (id_number IS NOT NULL AND id_number != \'\' AND id_number = ?))
              ORDER BY last_name, first_name LIMIT 5',
            [$this->schoolId(), $app['phone'], $app['id_number'] ?? ''],
        );
        return array_values(array_filter($rows, static fn (array $l): bool => $l['phone'] === $app['phone'] || ($app['id_number'] !== null && $l['id_number'] === $app['id_number'])));
    }

    /** @param array<string, mixed> $values */
    public function lockForUpdate(int $id): ?array
    {
        return $this->db->one('SELECT * FROM online_applications WHERE id = ? AND school_id = ? AND deleted_at IS NULL FOR UPDATE', [$id, $this->schoolId()]);
    }
}

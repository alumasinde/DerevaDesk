<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\Paginator;

/** Enquiry leads sent through the public school page. */
final class EnquiryRepository extends TenantRepository
{
    private const SELECT = 'SELECT q.*, c.name AS course_name, b.name AS branch_name,
               s.code AS status_code, s.name AS status_name, u.first_name AS handled_first, u.last_name AS handled_last
          FROM online_enquiries q
          JOIN online_enquiry_statuses s ON s.id = q.online_enquiry_status_id
          JOIN branches b ON b.id = q.branch_id
          LEFT JOIN courses c ON c.id = q.course_id
          LEFT JOIN users u ON u.id = q.handled_by_user_id';

    /** @param list<int>|null $branchIds */
    public function list(?array $branchIds, ?string $statusCode, string $search, int $page): Paginator
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'q.branch_id');
        $where = 'q.school_id = ? AND q.deleted_at IS NULL' . $branchSql;
        $params = [$this->schoolId(), ...$branchParams];
        if ($statusCode !== null) {
            $where .= ' AND s.code = ?';
            $params[] = $statusCode;
        }
        if ($search !== '') {
            $where .= ' AND (q.first_name LIKE ? OR q.last_name LIKE ? OR q.phone LIKE ?)';
            $like = self::like($search);
            array_push($params, $like, $like, $like);
        }
        return $this->paginate(
            self::SELECT . " WHERE {$where} ORDER BY (s.code = 'new') DESC, q.created_at DESC",
            "SELECT COUNT(*) FROM online_enquiries q JOIN online_enquiry_statuses s ON s.id = q.online_enquiry_status_id WHERE {$where}",
            $params,
            $page,
        );
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE q.id = ? AND q.school_id = ? AND q.deleted_at IS NULL', [$id, $this->schoolId()]);
    }

    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        return $this->insert('online_enquiries', ['school_id' => $this->schoolId()] + $values);
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $this->updateWhere('online_enquiries', $values, ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    /** New enquiries per branch scope, for the dashboard. @param list<int>|null $branchIds */
    public function newCount(?array $branchIds): int
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'q.branch_id');
        return (int) $this->db->value(
            "SELECT COUNT(*) FROM online_enquiries q JOIN online_enquiry_statuses s ON s.id = q.online_enquiry_status_id
              WHERE q.school_id = ? AND q.deleted_at IS NULL AND s.code = 'new'{$branchSql}",
            [$this->schoolId(), ...$branchParams],
        );
    }
}

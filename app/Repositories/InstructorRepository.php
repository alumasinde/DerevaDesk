<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\Paginator;

/** Instructors: staff members with an NTSA instructor licence and the classes they teach. */
final class InstructorRepository extends TenantRepository
{
    private const SELECT = 'SELECT i.*, u.first_name, u.middle_name, u.last_name, u.phone, u.is_active AS user_is_active, b.name AS branch_name,
                    (SELECT GROUP_CONCAT(lc.code ORDER BY lc.sort_order SEPARATOR \', \')
                       FROM instructor_licence_classes ilc JOIN licence_classes lc ON lc.id = ilc.licence_class_id
                      WHERE ilc.instructor_id = i.id) AS class_codes
               FROM instructors i
               JOIN users u ON u.id = i.user_id
               JOIN branches b ON b.id = i.branch_id';

    /** @param list<int>|null $branchIds */
    public function list(?array $branchIds, string $search, ?int $branchId, string $status, int $page, ?string $sort = null, ?string $dir = null): Paginator
    {
        $where = 'i.school_id = ?';
        $params = [$this->schoolId()];
        $where .= match ($status) {
            'deleted' => ' AND i.deleted_at IS NOT NULL',
            'inactive' => ' AND i.deleted_at IS NULL AND i.is_active = 0',
            default => ' AND i.deleted_at IS NULL',
        };
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'i.branch_id');
        $where .= $branchSql;
        array_push($params, ...$branchParams);
        if ($branchId !== null) {
            $where .= ' AND i.branch_id = ?';
            $params[] = $branchId;
        }
        if ($search !== '') {
            $where .= ' AND (u.first_name LIKE ? OR u.middle_name LIKE ? OR u.last_name LIKE ? OR i.licence_no LIKE ?)';
            $term = self::like($search);
            array_push($params, $term, $term, $term, $term);
        }
        $order = self::orderBy(['name' => 'u.last_name', 'expiry' => 'i.licence_expires_on'], $sort, $dir, 'u.first_name');
        return $this->paginate(
            self::SELECT . " WHERE {$where} ORDER BY {$order}, u.last_name, i.id",
            "SELECT COUNT(*) FROM instructors i JOIN users u ON u.id = i.user_id WHERE {$where}",
            $params,
            $page,
        );
    }

    /** @return array<string, mixed>|null */
    public function find(int $id, bool $withDeleted = false): ?array
    {
        return $this->db->one(
            self::SELECT . ' WHERE i.id = ? AND i.school_id = ?' . ($withDeleted ? '' : ' AND i.deleted_at IS NULL'),
            [$id, $this->schoolId()],
        );
    }

    /** The live instructor record of a user, if they have one. @return array<string, mixed>|null */
    public function findByUser(int $userId): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE i.user_id = ? AND i.school_id = ? AND i.deleted_at IS NULL', [$userId, $this->schoolId()]);
    }

    public function userTaken(int $userId, ?int $exceptId = null): bool
    {
        return (bool) $this->db->value(
            'SELECT COUNT(*) FROM instructors WHERE school_id = ? AND user_id = ? AND deleted_at IS NULL AND id <> ?',
            [$this->schoolId(), $userId, $exceptId ?? 0],
        );
    }

    /**
     * Live, active staff who could become instructors (not one already).
     *
     * @return list<array{value: int, label: string}>
     */
    public function staffOptions(?int $includeUserId = null): array
    {
        $rows = $this->db->all(
            'SELECT u.id, u.first_name, u.middle_name, u.last_name, u.phone FROM users u
              WHERE u.school_id = ? AND u.deleted_at IS NULL AND u.is_active = 1
                AND (u.id = ? OR NOT EXISTS (SELECT 1 FROM instructors i WHERE i.user_id = u.id AND i.deleted_at IS NULL))
              ORDER BY u.first_name, u.last_name',
            [$this->schoolId(), $includeUserId ?? 0],
        );
        return array_map(static fn (array $r): array => [
            'value' => (int) $r['id'],
            'label' => \App\Support\PersonName::fromRow($r) . ' (' . \App\Support\Phone::format((string) $r['phone']) . ')',
        ], $rows);
    }

    /** @return list<int> */
    public function classIds(int $instructorId): array
    {
        return array_map('intval', array_column($this->db->all(
            'SELECT ilc.licence_class_id FROM instructor_licence_classes ilc JOIN instructors i ON i.id = ilc.instructor_id
              WHERE ilc.instructor_id = ? AND i.school_id = ?',
            [$instructorId, $this->schoolId()],
        ), 'licence_class_id'));
    }

    /** @param list<int> $classIds */
    public function setClasses(int $instructorId, array $classIds): void
    {
        $this->db->run(
            'DELETE ilc FROM instructor_licence_classes ilc JOIN instructors i ON i.id = ilc.instructor_id WHERE ilc.instructor_id = ? AND i.school_id = ?',
            [$instructorId, $this->schoolId()],
        );
        foreach (array_unique($classIds) as $classId) {
            $this->db->run(
                'INSERT INTO instructor_licence_classes (instructor_id, licence_class_id, created_at) VALUES (?, ?, ?)',
                [$instructorId, $classId, $this->db->now()],
            );
        }
    }

    /**
     * Live instructors of the given branches, for selects and the diary.
     *
     * @param list<int>|null $branchIds
     * @return list<array<string, mixed>>
     */
    public function forBranches(?array $branchIds, bool $activeOnly = false): array
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'i.branch_id');
        return $this->db->all(
            self::SELECT . ' WHERE i.school_id = ? AND i.deleted_at IS NULL' . ($activeOnly ? ' AND i.is_active = 1' : '') . $branchSql . ' ORDER BY u.first_name, u.last_name',
            [$this->schoolId(), ...$branchParams],
        );
    }

    /** Locks the instructor's row so two bookings for them run one after the other. */
    public function lock(int $id): void
    {
        $this->db->one('SELECT id FROM instructors WHERE id = ? AND school_id = ? FOR UPDATE', [$id, $this->schoolId()]);
    }

    /** @param array<string, mixed> $values */
    /** All live instructors with credential fields, for the NTSA export. @return list<array<string, mixed>> */
    public function exportAll(?array $branchIds): array
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'i.branch_id');
        return $this->db->all(
            self::SELECT . ' WHERE i.school_id = ? AND i.deleted_at IS NULL' . $branchSql . ' ORDER BY u.first_name, u.last_name',
            [$this->schoolId(), ...$branchParams],
        );
    }

    public function create(array $values): int
    {
        return $this->insert('instructors', ['school_id' => $this->schoolId()] + $values);
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $this->updateWhere('instructors', $values, ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    public function softDelete(int $id): void
    {
        $this->updateWhere('instructors', ['deleted_at' => $this->db->now()], ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    public function restore(int $id): void
    {
        $this->updateWhere('instructors', ['deleted_at' => null], ['id' => $id, 'school_id' => $this->schoolId()]);
    }
}

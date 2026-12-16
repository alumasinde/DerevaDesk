<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\Paginator;

final class CourseRepository extends TenantRepository
{
    public function list(string $search, ?int $classId, bool $deleted, int $page, ?string $sort = null, ?string $dir = null): Paginator
    {
        $where = 'c.school_id = ?' . ($deleted ? ' AND c.deleted_at IS NOT NULL' : ' AND c.deleted_at IS NULL');
        $params = [$this->schoolId()];
        if ($search !== '') {
            $where .= ' AND c.name LIKE ?';
            $params[] = self::like($search);
        }
        if ($classId !== null) {
            $where .= ' AND c.licence_class_id = ?';
            $params[] = $classId;
        }
        $order = self::orderBy(['name' => 'c.name', 'price' => 'c.price', 'class' => 'lc.sort_order'], $sort, $dir, 'lc.sort_order');
        return $this->paginate(
            "SELECT c.*, lc.code AS class_code, lc.name AS class_name
               FROM courses c JOIN licence_classes lc ON lc.id = c.licence_class_id
              WHERE {$where} ORDER BY {$order}, c.name",
            "SELECT COUNT(*) FROM courses c WHERE {$where}",
            $params,
            $page,
        );
    }

    /** @return array<string, mixed>|null */
    public function find(int $id, bool $withDeleted = false): ?array
    {
        return $this->db->one(
            'SELECT c.*, lc.code AS class_code, lc.name AS class_name FROM courses c JOIN licence_classes lc ON lc.id = c.licence_class_id
              WHERE c.id = ? AND c.school_id = ?' . ($withDeleted ? '' : ' AND c.deleted_at IS NULL'),
            [$id, $this->schoolId()],
        );
    }

    /** @return list<array{value: int, label: string}> */
    public function options(): array
    {
        $rows = $this->db->all(
            'SELECT c.id, c.name, c.price, lc.code FROM courses c JOIN licence_classes lc ON lc.id = c.licence_class_id
              WHERE c.school_id = ? AND c.deleted_at IS NULL AND c.is_active = 1 ORDER BY lc.sort_order, c.name',
            [$this->schoolId()],
        );
        return array_map(static fn (array $r): array => [
            'value' => (int) $r['id'],
            'label' => $r['name'] . ' (' . $r['code'] . ', KES ' . number_format((float) $r['price']) . ')',
        ], $rows);
    }

    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        return $this->insert('courses', ['school_id' => $this->schoolId()] + $values);
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $this->updateWhere('courses', $values, ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    public function softDelete(int $id): void
    {
        $this->updateWhere('courses', ['deleted_at' => $this->db->now()], ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    public function restore(int $id): void
    {
        $this->updateWhere('courses', ['deleted_at' => null], ['id' => $id, 'school_id' => $this->schoolId()]);
    }
}

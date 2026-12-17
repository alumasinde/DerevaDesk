<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\Paginator;

/** Training cars of a school. */
final class VehicleRepository extends TenantRepository
{
    private const SELECT = 'SELECT v.*, lc.code AS class_code, lc.name AS class_name, b.name AS branch_name
               FROM vehicles v
               JOIN licence_classes lc ON lc.id = v.licence_class_id
               JOIN branches b ON b.id = v.branch_id';

    /** @param list<int>|null $branchIds */
    public function list(?array $branchIds, string $search, ?int $branchId, string $status, int $page, ?string $sort = null, ?string $dir = null): Paginator
    {
        $where = 'v.school_id = ?';
        $params = [$this->schoolId()];
        $where .= match ($status) {
            'deleted' => ' AND v.deleted_at IS NOT NULL',
            'off_road' => ' AND v.deleted_at IS NULL AND v.is_active = 0',
            default => ' AND v.deleted_at IS NULL',
        };
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'v.branch_id');
        $where .= $branchSql;
        array_push($params, ...$branchParams);
        if ($branchId !== null) {
            $where .= ' AND v.branch_id = ?';
            $params[] = $branchId;
        }
        if ($search !== '') {
            $where .= ' AND (v.plate LIKE ? OR REPLACE(v.plate, \' \', \'\') LIKE ? OR v.make_model LIKE ?)';
            array_push($params, self::like($search), self::like(str_replace(' ', '', $search)), self::like($search));
        }
        $order = self::orderBy([
            'plate' => 'v.plate', 'class' => 'lc.sort_order', 'insurance' => 'v.insurance_expires_on', 'inspection' => 'v.inspection_expires_on',
        ], $sort, $dir, 'v.plate');
        return $this->paginate(
            self::SELECT . " WHERE {$where} ORDER BY {$order}, v.id",
            "SELECT COUNT(*) FROM vehicles v WHERE {$where}",
            $params,
            $page,
        );
    }

    /** @return array<string, mixed>|null */
    public function find(int $id, bool $withDeleted = false): ?array
    {
        return $this->db->one(
            self::SELECT . ' WHERE v.id = ? AND v.school_id = ?' . ($withDeleted ? '' : ' AND v.deleted_at IS NULL'),
            [$id, $this->schoolId()],
        );
    }

    /** The school's plan name and car limit (null limit = no limit). @return array{name: string, max_vehicles: ?int} */
    public function planLimit(): array
    {
        $row = $this->db->one(
            'SELECT p.name, p.max_vehicles FROM schools s JOIN plans p ON p.id = s.plan_id WHERE s.id = ?',
            [$this->schoolId()],
        );
        return [
            'name' => (string) ($row['name'] ?? ''),
            'max_vehicles' => isset($row['max_vehicles']) ? (int) $row['max_vehicles'] : null,
        ];
    }

    /** Cars that count toward the plan limit: every car not deleted, on or off the road. */
    public function countLive(): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM vehicles WHERE school_id = ? AND deleted_at IS NULL', [$this->schoolId()]);
    }

    public function plateTaken(string $plate, ?int $exceptId = null): bool
    {
        return (bool) $this->db->value(
            'SELECT COUNT(*) FROM vehicles WHERE school_id = ? AND plate = ? AND deleted_at IS NULL AND id <> ?',
            [$this->schoolId(), $plate, $exceptId ?? 0],
        );
    }

    /**
     * Live cars of the given branches, for selects and the diary.
     *
     * @param list<int>|null $branchIds
     * @return list<array<string, mixed>>
     */
    public function forBranches(?array $branchIds, bool $onRoadOnly = false): array
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'v.branch_id');
        return $this->db->all(
            self::SELECT . ' WHERE v.school_id = ? AND v.deleted_at IS NULL' . ($onRoadOnly ? ' AND v.is_active = 1' : '') . $branchSql . ' ORDER BY v.plate',
            [$this->schoolId(), ...$branchParams],
        );
    }

    /** Locks the car's row so two bookings for it run one after the other. */
    public function lock(int $id): void
    {
        $this->db->one('SELECT id FROM vehicles WHERE id = ? AND school_id = ? FOR UPDATE', [$id, $this->schoolId()]);
    }

    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        return $this->insert('vehicles', ['school_id' => $this->schoolId()] + $values);
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $this->updateWhere('vehicles', $values, ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    public function softDelete(int $id): void
    {
        $this->updateWhere('vehicles', ['deleted_at' => $this->db->now()], ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    public function restore(int $id): void
    {
        $this->updateWhere('vehicles', ['deleted_at' => null], ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    /** @param array<string, mixed> $values */
    public function recordCheck(array $values): int
    {
        return $this->insert('vehicle_safety_checks', ['school_id' => $this->schoolId()] + $values);
    }

    /** The car's newest safety check, with who did it. @return array<string, mixed>|null */
    public function latestCheck(int $vehicleId): ?array
    {
        return $this->db->one(
            'SELECT c.*, u.first_name AS checked_by_first_name, u.last_name AS checked_by_last_name
               FROM vehicle_safety_checks c LEFT JOIN users u ON u.id = c.checked_by_user_id
              WHERE c.vehicle_id = ? AND c.school_id = ? AND c.deleted_at IS NULL
              ORDER BY c.checked_on DESC, c.id DESC LIMIT 1',
            [$vehicleId, $this->schoolId()],
        );
    }

    /** All cars with their latest safety check, for the NTSA export. @return list<array<string, mixed>> */
    public function exportWithChecks(): array
    {
        return $this->db->all(
            str_replace('SELECT v.*', 'SELECT c.*, v.*', self::SELECT) . ' LEFT JOIN vehicle_safety_checks c ON c.id = (
                    SELECT c2.id FROM vehicle_safety_checks c2
                     WHERE c2.vehicle_id = v.id AND c2.deleted_at IS NULL
                     ORDER BY c2.checked_on DESC, c2.id DESC LIMIT 1)
              WHERE v.school_id = ? AND v.deleted_at IS NULL ORDER BY v.plate',
            [$this->schoolId()],
        );
    }
}

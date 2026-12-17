<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\Paginator;
use App\Support\Phone;

final class LearnerRepository extends TenantRepository
{
    /** @param list<int>|null $branchIds */
    public function list(?array $branchIds, string $search, ?int $branchId, string $balance, bool $deleted, int $page, ?string $sort = null, ?string $dir = null): Paginator
    {
        [$where, $params, $balanceSql] = $this->where($branchIds, $search, $branchId, $balance, $deleted);
        $order = $sort === null
            ? 'l.created_at DESC'
            : self::orderBy(['name' => 'l.last_name', 'no' => 'l.learner_no', 'joined' => 'l.created_at', 'balance' => 'balance'], $sort, $dir, 'l.created_at');
        return $this->paginate(
            "SELECT l.id, l.learner_no, l.first_name, l.middle_name, l.last_name, l.phone, l.branch_id, l.created_at, l.deleted_at,
                    b.name AS branch_name, {$balanceSql} AS balance
               FROM learners l JOIN branches b ON b.id = l.branch_id
              WHERE {$where} ORDER BY {$order}, l.id DESC",
            "SELECT COUNT(*) FROM learners l WHERE {$where}",
            $params,
            $page,
        );
    }

    /**
     * Every learner the list filters match, with the fields for the CSV export.
     *
     * @param list<int>|null $branchIds
     * @return list<array<string, mixed>>
     */
    public function export(?array $branchIds, string $search, ?int $branchId, string $balance, bool $deleted, int $limit): array
    {
        [$where, $params, $balanceSql] = $this->where($branchIds, $search, $branchId, $balance, $deleted);
        return $this->db->all(
            "SELECT l.id, l.learner_no, l.first_name, l.middle_name, l.last_name, l.phone, l.email, l.id_number, l.date_of_birth,
                    l.provisional_licence_no, l.provisional_expires_on, l.created_at,
                    b.name AS branch_name, g.name AS gender_name, dt.name AS id_document_type_name, {$balanceSql} AS balance
               FROM learners l
               JOIN branches b ON b.id = l.branch_id
               LEFT JOIN genders g ON g.id = l.gender_id
               LEFT JOIN id_document_types dt ON dt.id = l.id_document_type_id
              WHERE {$where} ORDER BY l.learner_no, l.id LIMIT " . max(1, $limit),
            $params,
        );
    }

    /**
     * @param list<int>|null $branchIds
     * @return array{0: string, 1: list<mixed>, 2: string}
     */
    private function where(?array $branchIds, string $search, ?int $branchId, string $balance, bool $deleted): array
    {
        [$branchSql, $branchParams] = self::branchFilter($branchIds, 'l.branch_id');
        $where = 'l.school_id = ?' . ($deleted ? ' AND l.deleted_at IS NOT NULL' : ' AND l.deleted_at IS NULL') . $branchSql;
        $params = [$this->schoolId(), ...$branchParams];
        if ($search !== '') {
            $where .= ' AND (l.first_name LIKE ? OR l.middle_name LIKE ? OR l.last_name LIKE ? OR l.learner_no LIKE ? OR l.phone LIKE ? OR l.id_number = ?)';
            $term = self::like($search);
            $params = [...$params, $term, $term, $term, $term, self::like(Phone::searchTerm($search)), $search];
        }
        if ($branchId !== null) {
            $where .= ' AND l.branch_id = ?';
            $params[] = $branchId;
        }
        $balanceSql = '(SELECT COALESCE(SUM(e.balance), 0) FROM enrolments e WHERE e.learner_id = l.id AND e.school_id = l.school_id AND e.deleted_at IS NULL)';
        if ($balance === 'owing') {
            $where .= " AND {$balanceSql} > 0";
        } elseif ($balance === 'clear') {
            $where .= " AND {$balanceSql} <= 0";
        }
        return [$where, $params, $balanceSql];
    }

    /** @return array<string, mixed>|null */
    public function find(int $id, bool $withDeleted = false): ?array
    {
        return $this->db->one(
            'SELECT l.*, b.name AS branch_name, g.name AS gender_name, dt.name AS id_document_type_name, gr.name AS guardian_relationship_name,
                    kr.name AS kin_relationship_name
               FROM learners l
               JOIN branches b ON b.id = l.branch_id
               LEFT JOIN genders g ON g.id = l.gender_id
               LEFT JOIN id_document_types dt ON dt.id = l.id_document_type_id
               LEFT JOIN guardian_relationships gr ON gr.id = l.guardian_relationship_id
               LEFT JOIN next_of_kin_relationships kr ON kr.id = l.next_of_kin_relationship_id
              WHERE l.id = ? AND l.school_id = ?' . ($withDeleted ? '' : ' AND l.deleted_at IS NULL'),
            [$id, $this->schoolId()],
        );
    }

    /** Learners with the same phone or ID number, to warn about duplicates. @return list<array<string, mixed>> */
    public function possibleDuplicates(string $phone, ?string $idNumber, ?int $exceptId = null): array
    {
        return $this->db->all(
            'SELECT id, learner_no, first_name, middle_name, last_name FROM learners
              WHERE school_id = ? AND deleted_at IS NULL AND id <> ? AND (phone = ? OR (id_number IS NOT NULL AND id_number = ?)) LIMIT 5',
            [$this->schoolId(), $exceptId ?? 0, $phone, $idNumber ?? ''],
        );
    }

    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        return $this->insert('learners', ['school_id' => $this->schoolId()] + $values);
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $this->updateWhere('learners', $values, ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    public function softDelete(int $id): void
    {
        $this->updateWhere('learners', ['deleted_at' => $this->db->now()], ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    public function restore(int $id): void
    {
        $this->updateWhere('learners', ['deleted_at' => null], ['id' => $id, 'school_id' => $this->schoolId()]);
    }

    /** Learner id for a learner number (as typed on an M-Pesa payment). */
    public function idByLearnerNo(string $learnerNo): ?int
    {
        $id = $this->db->value('SELECT id FROM learners WHERE school_id = ? AND learner_no = ? AND deleted_at IS NULL', [$this->schoolId(), $learnerNo]);
        return $id === null ? null : (int) $id;
    }

    /** @return list<int> ids of learners with this phone (at most two, enough to tell one from many) */
    public function idsByPhone(string $phone): array
    {
        return array_map('intval', array_column($this->db->all('SELECT id FROM learners WHERE school_id = ? AND phone = ? AND deleted_at IS NULL LIMIT 2', [$this->schoolId(), $phone]), 'id'));
    }
}

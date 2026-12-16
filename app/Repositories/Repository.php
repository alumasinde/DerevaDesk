<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Support\Paginator;

/** Base for repositories: the only layer that writes SQL. */
abstract class Repository
{
    public function __construct(protected readonly Database $db)
    {
    }

    /**
     * Pages a query in SQL. $sql is the SELECT without LIMIT; $countSql counts the same rows.
     *
     * @param array<int, mixed> $params
     */
    protected function paginate(string $sql, string $countSql, array $params, int $page, int $perPage = 25): Paginator
    {
        $page = max(1, $page);
        $total = (int) $this->db->value($countSql, $params);
        $items = $this->db->all($sql . ' LIMIT ' . $perPage . ' OFFSET ' . Paginator::offset($page, $perPage), $params);
        return new Paginator($items, $total, $page, $perPage);
    }

    /** @param array<string, mixed> $values */
    protected function insert(string $table, array $values): int
    {
        $now = $this->db->now();
        $values += ['created_at' => $now, 'updated_at' => $now];
        $columns = array_keys($values);
        $this->db->run(
            sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(', ', $columns), implode(', ', array_fill(0, count($columns), '?'))),
            array_values($values),
        );
        return $this->db->lastInsertId();
    }

    /**
     * Updates by id with extra WHERE conditions (tenant scoping). Returns rows changed.
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed> $where column => value
     */
    protected function updateWhere(string $table, array $values, array $where): int
    {
        $values['updated_at'] = $this->db->now();
        $set = implode(', ', array_map(static fn (string $c): string => "{$c} = ?", array_keys($values)));
        $conditions = implode(' AND ', array_map(static fn (string $c): string => "{$c} = ?", array_keys($where)));
        return $this->db->run("UPDATE {$table} SET {$set} WHERE {$conditions}", [...array_values($values), ...array_values($where)])->rowCount();
    }

    /** LIKE pattern with wildcards escaped. */
    protected static function like(string $term): string
    {
        return '%' . addcslashes($term, '%_\\') . '%';
    }

    /**
     * Whitelisted ORDER BY.
     *
     * @param array<string, string> $columns sort key => SQL expression
     */
    protected static function orderBy(array $columns, ?string $sort, ?string $dir, string $default): string
    {
        $expression = $columns[$sort ?? ''] ?? $default;
        return $expression . (strtolower((string) $dir) === 'desc' ? ' DESC' : ' ASC');
    }
}

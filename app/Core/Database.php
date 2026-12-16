<?php

declare(strict_types=1);

namespace App\Core;

use Closure;
use PDO;
use PDOStatement;
use Throwable;

/**
 * Thin PDO wrapper. One connection per process, UTC session time zone,
 * utf8mb4_unicode_ci on both MariaDB 10.11 and MySQL 8, nested transactions
 * through savepoints. Only repositories (and the migration runner) use it.
 */
final class Database
{
    private int $depth = 0;

    private ?PDO $connection;

    /** @var (Closure(): PDO)|null */
    private ?Closure $connector;

    /**
     * Takes a PDO or a function that makes one. With a function the
     * connection opens on the first query, so pages that need no database
     * (and the health check reporting it down) still work when it is away.
     *
     * @param PDO|Closure(): PDO $pdo
     */
    public function __construct(PDO|Closure $pdo)
    {
        $this->connection = $pdo instanceof PDO ? $pdo : null;
        $this->connector = $pdo instanceof Closure ? $pdo : null;
    }

    public static function fromConfig(Config $config): self
    {
        // DB_SOCKET (a Unix socket path) wins over DB_HOST and DB_PORT when it is set.
        $socket = $config->get('DB_SOCKET');
        $dsn = $socket !== null
            ? sprintf('mysql:unix_socket=%s;dbname=%s;charset=utf8mb4', $socket, $config->string('DB_DATABASE', 'derevadesk'))
            : sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                $config->string('DB_HOST', '127.0.0.1'),
                $config->int('DB_PORT', 3306),
                $config->string('DB_DATABASE', 'derevadesk'),
            );
        $username = $config->string('DB_USERNAME');
        $password = $config->string('DB_PASSWORD');
        return new self(static function () use ($dsn, $username, $password): PDO {
            $pdo = new PDO($dsn, $username, $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
                PDO::ATTR_TIMEOUT => 5,
            ]);
            $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '+00:00'");
            return $pdo;
        });
    }

    public function pdo(): PDO
    {
        if ($this->connection === null) {
            $this->connection = ($this->connector ?? throw new \LogicException('No database connection.'))();
            $this->connector = null;
        }
        return $this->connection;
    }

    /** @param array<int|string, mixed> $params */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->pdo()->prepare($sql);
        foreach ($params as $key => $value) {
            $name = is_int($key) ? $key + 1 : ':' . ltrim((string) $key, ':');
            $type = match (true) {
                is_int($value) => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_INT,
                $value === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $statement->bindValue($name, is_bool($value) ? (int) $value : $value, $type);
        }
        $statement->execute();
        return $statement;
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>|null
     */
    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /**
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function all(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    /** @param array<int|string, mixed> $params */
    public function value(string $sql, array $params = []): mixed
    {
        $value = $this->run($sql, $params)->fetchColumn();
        return $value === false ? null : $value;
    }

    public function lastInsertId(): int
    {
        return (int) $this->pdo()->lastInsertId();
    }

    /**
     * Runs the callback in a transaction. Nested calls use savepoints, so a
     * service can call another service and tests can wrap everything in one
     * outer transaction that is rolled back.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $this->begin();
        try {
            $result = $callback();
            $this->commit();
            return $result;
        } catch (Throwable $e) {
            $this->rollBack();
            throw $e;
        }
    }

    public function begin(): void
    {
        if ($this->depth === 0) {
            $this->pdo()->beginTransaction();
        } else {
            $this->pdo()->exec('SAVEPOINT sp' . $this->depth);
        }
        $this->depth++;
    }

    public function commit(): void
    {
        $this->depth--;
        if ($this->depth === 0) {
            $this->pdo()->commit();
        } else {
            $this->pdo()->exec('RELEASE SAVEPOINT sp' . $this->depth);
        }
    }

    public function rollBack(): void
    {
        $this->depth--;
        if ($this->depth === 0) {
            $this->pdo()->rollBack();
        } else {
            $this->pdo()->exec('ROLLBACK TO SAVEPOINT sp' . $this->depth);
        }
    }

    public function inTransaction(): bool
    {
        return $this->depth > 0;
    }

    public function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}

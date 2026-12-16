<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Applies numbered SQL files from database/migrations in order and records
 * them in the `migrations` table. Files only move forward; each statement is
 * written to be safe to run again (CREATE TABLE IF NOT EXISTS and so on).
 */
final class Migrator
{
    public function __construct(private readonly Database $db, private readonly string $path)
    {
    }

    /** @return list<string> names of migrations applied in this run */
    public function migrate(?callable $log = null): array
    {
        $this->db->run(
            'CREATE TABLE IF NOT EXISTS migrations (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                migration VARCHAR(191) NOT NULL,
                applied_at DATETIME NOT NULL,
                UNIQUE KEY migrations_migration_unique (migration)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $done = array_column($this->db->all('SELECT migration FROM migrations'), 'migration');
        $files = glob($this->path . '/*.sql') ?: [];
        sort($files, SORT_STRING);

        $applied = [];
        foreach ($files as $file) {
            $name = basename($file, '.sql');
            if (in_array($name, $done, true)) {
                continue;
            }
            foreach (self::statements((string) file_get_contents($file)) as $statement) {
                $this->db->pdo()->exec($statement);
            }
            $this->db->run('INSERT INTO migrations (migration, applied_at) VALUES (?, ?)', [$name, $this->db->now()]);
            $applied[] = $name;
            if ($log) {
                $log("Migrated: {$name}");
            }
        }
        return $applied;
    }

    /**
     * Splits a SQL file on semicolons that end a line, skipping comment lines.
     *
     * @return list<string>
     */
    public static function statements(string $sql): array
    {
        $lines = array_filter(
            preg_split('/\R/', $sql) ?: [],
            static fn (string $line): bool => !str_starts_with(ltrim($line), '--'),
        );
        $parts = preg_split('/;\s*(?:\R|$)/', implode("\n", $lines)) ?: [];
        return array_values(array_filter(array_map('trim', $parts), static fn (string $s): bool => $s !== ''));
    }
}

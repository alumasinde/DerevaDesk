<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Migrator;
use App\Core\Seeder;

final class SchemaTest extends IntegrationTestCase
{
    public function testMigrationsAndSeedsCanRunAgain(): void
    {
        $permissions = (int) $this->db->value('SELECT COUNT(*) FROM permissions');
        $templates = (int) $this->db->value('SELECT COUNT(*) FROM roles WHERE school_id IS NULL');
        self::assertGreaterThan(80, $permissions, 'The permission catalogue should be granular.');

        // DDL commits implicitly in MySQL, so step out of the test transaction.
        $this->db->rollBack();
        self::assertSame([], (new Migrator($this->db, self::basePath() . '/database/migrations'))->migrate());
        (new Seeder($this->db, self::basePath() . '/database/seeds'))->run();
        $this->db->begin();

        self::assertSame($permissions, (int) $this->db->value('SELECT COUNT(*) FROM permissions'));
        self::assertSame($templates, (int) $this->db->value('SELECT COUNT(*) FROM roles WHERE school_id IS NULL'));
    }

    public function testNoEnumColumnsAndNamesAreSplit(): void
    {
        $schema = (string) $this->db->value('SELECT DATABASE()');
        self::assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND data_type = 'enum'", [$schema]));
        foreach (['users', 'learners'] as $table) {
            $columns = array_column($this->db->all('SELECT column_name AS c FROM information_schema.columns WHERE table_schema = ? AND table_name = ?', [$schema, $table]), 'c');
            foreach (['first_name', 'middle_name', 'last_name', 'deleted_at'] as $column) {
                self::assertContains($column, $columns, "{$table}.{$column}");
            }
        }
    }

    public function testEveryTenantTableHasSoftDeletes(): void
    {
        $schema = (string) $this->db->value('SELECT DATABASE()');
        $tables = array_column($this->db->all(
            "SELECT DISTINCT table_name AS t FROM information_schema.columns WHERE table_schema = ? AND column_name = 'school_id'",
            [$schema],
        ), 't');
        foreach ($tables as $table) {
            if (in_array($table, ['audit_log', 'settings', 'school_counters'], true)) {
                continue;
            }
            $has = (int) $this->db->value("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = ? AND column_name = 'deleted_at'", [$schema, $table]);
            self::assertSame(1, $has, "{$table} has no deleted_at");
        }
    }
}

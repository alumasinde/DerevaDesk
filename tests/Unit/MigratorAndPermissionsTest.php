<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Migrator;
use App\Services\PermissionLoader;
use App\Support\Validator;
use App\Core\ValidationException;
use PHPUnit\Framework\TestCase;

final class MigratorAndPermissionsTest extends TestCase
{
    public function testSplitsSqlIntoStatements(): void
    {
        $sql = "-- comment; with semicolon\nCREATE TABLE a (id INT);\n\nINSERT INTO a VALUES (1);\n-- trailing\n";
        self::assertSame(['CREATE TABLE a (id INT)', 'INSERT INTO a VALUES (1)'], Migrator::statements($sql));
    }

    public function testMigrationsUseNoEnumColumns(): void
    {
        foreach (glob(dirname(__DIR__, 2) . '/database/migrations/*.sql') ?: [] as $file) {
            self::assertDoesNotMatchRegularExpression('/\bENUM\s*\(/i', (string) file_get_contents($file), basename($file) . ' uses ENUM; use a lookup table.');
        }
    }

    public function testMergeKeepsTheWidestBranchScope(): void
    {
        $merged = PermissionLoader::merge([
            ['code' => 'learners.view', 'branch_id' => 3],
            ['code' => 'learners.view', 'branch_id' => 4],
            ['code' => 'learners.view', 'branch_id' => 3],
            ['code' => 'payments.record', 'branch_id' => 3],
            ['code' => 'payments.record', 'branch_id' => null],
            ['code' => 'payments.record', 'branch_id' => 5],
        ]);
        self::assertSame(['learners.view' => [3, 4], 'payments.record' => null], $merged);
    }

    public function testValidatorCollectsErrors(): void
    {
        $v = new Validator(['first_name' => '  Jane ', 'phone' => '0712 345 678', 'amount' => '1,500', 'count' => '30', 'day' => '2026-02-30', 'pick' => '4']);
        self::assertSame('Jane', $v->name('first_name', 'a first name'));
        self::assertSame('254712345678', $v->phone('phone'));
        self::assertSame(150000, $v->money('amount', 'an amount'));
        self::assertNull($v->integer('count', 'a count', 1, 24));
        self::assertNull($v->date('day', 'a date'));
        self::assertNull($v->choice('pick', 'an option', [1, 2, 3]));
        self::assertNull($v->text('missing', 'a value'));
        self::assertSame(['count', 'day', 'pick', 'missing'], array_keys($v->errors()));
        $this->expectException(ValidationException::class);
        $v->throwIfFailed();
    }
}

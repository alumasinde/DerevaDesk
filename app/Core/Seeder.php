<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Idempotent seeds: lookup values and plans by `code`, the permission
 * catalogue, and the role templates. Running it twice changes nothing.
 * New school permissions are added to every locked (owner) role.
 */
final class Seeder
{
    public function __construct(private readonly Database $db, private readonly string $seedPath)
    {
    }

    public function run(): void
    {
        $this->db->transaction(function (): void {
            $this->lookups();
            $this->lessonTypeFlags();
            $this->lessonDefaults();
            $this->plans();
            $this->permissions();
            $this->roleTemplates();
            $this->syncLockedRoles();
        });
    }

    private function lookups(): void
    {
        /** @var array<string, list<array{0: string, 1: string, 2?: string}>> $lookups */
        $lookups = require $this->seedPath . '/lookups.php';
        foreach ($lookups as $table => $rows) {
            foreach ($rows as $i => $row) {
                $this->insertIfMissing($table, $row[0], [
                    'code' => $row[0],
                    'name' => $row[1],
                    'description' => $row[2] ?? null,
                    'sort_order' => ($i + 1) * 10,
                ]);
            }
        }
    }

    /** Rule flags on lesson types, updated in place because code reads them. */
    private function lessonTypeFlags(): void
    {
        /** @var array<string, array{needs_vehicle: int, needs_pdl: int, counts_toward_course: int}> $flags */
        $flags = require $this->seedPath . '/lesson_type_flags.php';
        foreach ($flags as $code => $values) {
            $this->db->run(
                'UPDATE lesson_types SET needs_vehicle = ?, needs_pdl = ?, counts_toward_course = ? WHERE code = ?',
                [$values['needs_vehicle'], $values['needs_pdl'], $values['counts_toward_course'], $code],
            );
        }
    }

    /** Proposed lesson mix per licence class; inserted once, then owned by the platform. */
    private function lessonDefaults(): void
    {
        /** @var array<string, array<string, int>> $defaults class code => type code => count */
        $defaults = require $this->seedPath . '/lesson_defaults.php';
        foreach ($defaults as $classCode => $counts) {
            $classId = $this->db->value('SELECT id FROM licence_classes WHERE code = ?', [$classCode]);
            foreach ($counts as $typeCode => $count) {
                $typeId = $this->db->value('SELECT id FROM lesson_types WHERE code = ?', [$typeCode]);
                if ($classId !== null && $typeId !== null) {
                    $this->db->run(
                        'INSERT INTO licence_class_lesson_defaults (licence_class_id, lesson_type_id, lesson_count, created_at, updated_at)
                         SELECT ?, ?, ?, ?, ? FROM DUAL
                          WHERE NOT EXISTS (SELECT 1 FROM licence_class_lesson_defaults d WHERE d.licence_class_id = ? AND d.lesson_type_id = ?)',
                        [(int) $classId, (int) $typeId, $count, $this->db->now(), $this->db->now(), (int) $classId, (int) $typeId],
                    );
                }
            }
        }
    }

    private function plans(): void
    {
        foreach (require $this->seedPath . '/plans.php' as $i => $plan) {
            $this->insertIfMissing('plans', $plan['code'], $plan + ['sort_order' => ($i + 1) * 10]);
        }
    }

    private function permissions(): void
    {
        /** @var array<string, array{0: string, 1: int, 2: array<string, array{0: string, 1: int}>}> $catalogue */
        $catalogue = require $this->seedPath . '/permissions.php';
        $moduleOrder = 0;
        foreach ($catalogue as $moduleCode => [$moduleName, $isPlatform, $permissions]) {
            $moduleOrder += 10;
            $this->insertIfMissing('permission_modules', $moduleCode, [
                'code' => $moduleCode,
                'name' => $moduleName,
                'is_platform' => $isPlatform,
                'sort_order' => $moduleOrder,
            ]);
            $moduleId = (int) $this->db->value('SELECT id FROM permission_modules WHERE code = ?', [$moduleCode]);
            $order = 0;
            foreach ($permissions as $code => [$name, $sensitive]) {
                $order += 10;
                $existing = $this->db->value('SELECT id FROM permissions WHERE code = ?', [$code]);
                if ($existing === null) {
                    $this->db->run(
                        'INSERT INTO permissions (permission_module_id, code, name, is_sensitive, is_platform, sort_order, created_at, updated_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                        [$moduleId, $code, $name, $sensitive, $isPlatform, $order, $this->db->now(), $this->db->now()],
                    );
                } else {
                    // The catalogue is defined by the code, so names and flags follow it.
                    $this->db->run(
                        'UPDATE permissions SET permission_module_id = ?, name = ?, is_sensitive = ?, is_platform = ?, sort_order = ?, deleted_at = NULL WHERE id = ?',
                        [$moduleId, $name, $sensitive, $isPlatform, $order, (int) $existing],
                    );
                }
            }
        }
        // A code taken out of the catalogue stops counting everywhere (roles keep the row, unused).
        $codes = array_merge(...array_map(static fn (array $m): array => array_keys($m[2]), array_values($catalogue)));
        $this->db->run(
            'UPDATE permissions SET deleted_at = ? WHERE deleted_at IS NULL AND code NOT IN (' . implode(', ', array_fill(0, count($codes), '?')) . ')',
            array_merge([$this->db->now()], $codes),
        );
    }

    private function roleTemplates(): void
    {
        /** @var array<string, array<string, mixed>> $templates */
        $templates = require $this->seedPath . '/role_templates.php';
        foreach ($templates as $code => $template) {
            $roleId = $this->db->value('SELECT id FROM roles WHERE school_id IS NULL AND template_code = ?', [$code]);
            if ($roleId === null) {
                $this->db->run(
                    'INSERT INTO roles (school_id, template_code, name, description, default_scope_all_branches, is_template, is_locked, is_platform, created_at, updated_at)
                     VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$code, $template['name'], $template['description'], (int) $template['all_branches'], $template['platform'] ? 0 : 1, (int) $template['locked'], (int) $template['platform'], $this->db->now(), $this->db->now()],
                );
                $roleId = $this->db->lastInsertId();
            } elseif ($template['platform']) {
                // Platform roles are edited in the platform portal; the seed only sets them up once.
                continue;
            }
            $wanted = $this->resolve($template['permissions']);
            $this->db->run('DELETE FROM role_permissions WHERE role_id = ?', [(int) $roleId]);
            foreach ($wanted as $permissionId) {
                $this->db->run('INSERT INTO role_permissions (role_id, permission_id, created_at) VALUES (?, ?, ?)', [(int) $roleId, $permissionId, $this->db->now()]);
            }
        }
    }

    /** Locked roles (school owners and platform admin) always hold every permission of their kind. */
    private function syncLockedRoles(): void
    {
        $this->db->run(
            'INSERT INTO role_permissions (role_id, permission_id, created_at)
             SELECT r.id, p.id, ?
               FROM roles r
               JOIN permissions p ON p.is_platform = r.is_platform AND p.deleted_at IS NULL
              WHERE r.is_locked = 1 AND r.deleted_at IS NULL
                AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission_id = p.id)',
            [$this->db->now()],
        );
    }

    /**
     * @param string|array<string, list<string>> $spec
     * @return list<int>
     */
    private function resolve(string|array $spec): array
    {
        $school = $this->db->all('SELECT id, code FROM permissions WHERE is_platform = 0 AND deleted_at IS NULL');
        $platform = $this->db->all('SELECT id, code FROM permissions WHERE is_platform = 1 AND deleted_at IS NULL');
        if ($spec === '*') {
            return array_map('intval', array_column($school, 'id'));
        }
        $matches = static function (string $code, array $patterns): bool {
            foreach ($patterns as $pattern) {
                if ($pattern === $code || (str_ends_with($pattern, '.*') && str_starts_with($code, substr($pattern, 0, -1)))) {
                    return true;
                }
            }
            return false;
        };
        $ids = [];
        if (isset($spec['only'])) {
            foreach ($school as $p) {
                if ($matches($p['code'], $spec['only'])) {
                    $ids[] = (int) $p['id'];
                }
            }
        }
        if (isset($spec['all_except'])) {
            foreach ($school as $p) {
                if (!$matches($p['code'], $spec['all_except'])) {
                    $ids[] = (int) $p['id'];
                }
            }
        }
        if (isset($spec['platform'])) {
            foreach ($platform as $p) {
                if ($matches($p['code'], $spec['platform'])) {
                    $ids[] = (int) $p['id'];
                }
            }
        }
        return $ids;
    }

    /** @param array<string, mixed> $values */
    private function insertIfMissing(string $table, string $code, array $values): void
    {
        if ($this->db->value("SELECT id FROM {$table} WHERE code = ?", [$code]) !== null) {
            return;
        }
        $values += ['created_at' => $this->db->now(), 'updated_at' => $this->db->now()];
        $columns = array_keys($values);
        $this->db->run(
            sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(', ', $columns), implode(', ', array_fill(0, count($columns), '?'))),
            array_values($values),
        );
    }
}

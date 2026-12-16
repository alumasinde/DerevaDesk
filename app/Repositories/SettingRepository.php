<?php

declare(strict_types=1);

namespace App\Repositories;

final class SettingRepository extends TenantRepository
{
    /** @return array<string, string> */
    public function all(): array
    {
        $rows = $this->db->all('SELECT setting_key, value FROM settings WHERE school_id = ? AND deleted_at IS NULL', [$this->schoolId()]);
        return array_column($rows, 'value', 'setting_key');
    }

    public function set(string $key, ?string $value): void
    {
        $exists = $this->db->value('SELECT id FROM settings WHERE school_id = ? AND setting_key = ?', [$this->schoolId(), $key]);
        if ($exists === null) {
            $this->insert('settings', ['school_id' => $this->schoolId(), 'setting_key' => $key, 'value' => $value]);
        } else {
            $this->updateWhere('settings', ['value' => $value, 'deleted_at' => null], ['id' => (int) $exists, 'school_id' => $this->schoolId()]);
        }
    }
}

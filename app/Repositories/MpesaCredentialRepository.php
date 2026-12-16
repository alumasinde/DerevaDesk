<?php

declare(strict_types=1);

namespace App\Repositories;

/** A school's Daraja credentials (secrets stay encrypted here; services decrypt). */
final class MpesaCredentialRepository extends TenantRepository
{
    private const SELECT = 'SELECT mc.*, me.code AS environment_code, me.name AS environment_name,
                    mst.code AS shortcode_type_code, mst.name AS shortcode_type_name
               FROM mpesa_credentials mc
               JOIN mpesa_environments me ON me.id = mc.mpesa_environment_id
               JOIN mpesa_shortcode_types mst ON mst.id = mc.mpesa_shortcode_type_id';

    /** @return array<string, mixed>|null */
    public function current(): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE mc.school_id = ? AND mc.deleted_at IS NULL', [$this->schoolId()]);
    }

    /**
     * Finds the school a callback belongs to from the hash of the token in its URL.
     * Cross-tenant by nature: it runs before any school is known.
     *
     * @return array<string, mixed>|null
     */
    public function findByTokenHashAcrossSchools(string $hash): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE mc.callback_token_hash = ? AND mc.deleted_at IS NULL', [$hash]);
    }

    /** @param array<string, mixed> $values */
    public function save(array $values): void
    {
        $id = $this->db->value('SELECT id FROM mpesa_credentials WHERE school_id = ?', [$this->schoolId()]);
        if ($id === null) {
            $this->insert('mpesa_credentials', ['school_id' => $this->schoolId()] + $values);
            return;
        }
        $this->updateWhere('mpesa_credentials', $values + ['deleted_at' => null], ['id' => (int) $id, 'school_id' => $this->schoolId()]);
    }

    /** @param array<string, mixed> $values */
    public function update(array $values): void
    {
        $this->updateWhere('mpesa_credentials', $values, ['school_id' => $this->schoolId()]);
    }
}

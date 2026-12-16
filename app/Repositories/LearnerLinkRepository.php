<?php

declare(strict_types=1);

namespace App\Repositories;

/** Learner links: a hashed token per learner, and the hashed one-time code sent to open it. */
final class LearnerLinkRepository extends TenantRepository
{
    private const SELECT = 'SELECT ll.*, l.first_name, l.middle_name, l.last_name, l.phone, l.learner_no, l.branch_id
               FROM learner_links ll
               JOIN learners l ON l.id = ll.learner_id';

    /** A live, unexpired link by its token hash. @return array<string, mixed>|null */
    public function findLive(string $tokenHash, string $nowUtc): ?array
    {
        return $this->db->one(
            self::SELECT . ' WHERE ll.token_hash = ? AND ll.school_id = ? AND ll.deleted_at IS NULL AND ll.expires_at > ? AND l.deleted_at IS NULL',
            [$tokenHash, $this->schoolId(), $nowUtc],
        );
    }

    /** @return array<string, mixed>|null the learner's live link */
    public function latestForLearner(int $learnerId, string $nowUtc): ?array
    {
        return $this->db->one(
            self::SELECT . ' WHERE ll.learner_id = ? AND ll.school_id = ? AND ll.deleted_at IS NULL AND ll.expires_at > ? ORDER BY ll.id DESC LIMIT 1',
            [$learnerId, $this->schoolId(), $nowUtc],
        );
    }

    /** Ends every live link of a learner (a new link replaces the old). */
    public function endForLearner(int $learnerId): void
    {
        $this->db->run(
            'UPDATE learner_links SET deleted_at = ?, updated_at = ? WHERE learner_id = ? AND school_id = ? AND deleted_at IS NULL',
            [$this->db->now(), $this->db->now(), $learnerId, $this->schoolId()],
        );
    }

    /** Locks the link while a code is checked. */
    public function lock(int $id): void
    {
        $this->db->one('SELECT id FROM learner_links WHERE id = ? AND school_id = ? FOR UPDATE', [$id, $this->schoolId()]);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE ll.id = ? AND ll.school_id = ? AND ll.deleted_at IS NULL', [$id, $this->schoolId()]);
    }

    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        return $this->insert('learner_links', ['school_id' => $this->schoolId()] + $values);
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $this->updateWhere('learner_links', $values, ['id' => $id, 'school_id' => $this->schoolId()]);
    }
}

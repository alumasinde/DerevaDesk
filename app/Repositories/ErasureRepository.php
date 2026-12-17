<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Erasing personal details for good. Every method names its school explicitly, because the
 * retention job erases closed schools with no tenant context. Money records stay: amounts,
 * receipt numbers, dates and M-Pesa receipt codes, so the school's books still add up.
 * See docs/15-privacy-and-consent.md#erasing-a-learner.
 */
final class ErasureRepository extends Repository
{
    private const ERASED_FIRST = 'Erased';
    private const ERASED_LAST = 'learner';
    private const ERASED_TEXT = '[erased]';

    /**
     * Blanks one learner and what points back to them: their messages, lesson notes, payment notes,
     * M-Pesa payer details and links. Returns the number of rows changed.
     */
    public function eraseLearnerForSchool(int $schoolId, int $learnerId, ?int $userId, string $reason, string $now): int
    {
        $learner = $this->db->one('SELECT id, phone FROM learners WHERE id = ? AND school_id = ? AND erased_at IS NULL', [$learnerId, $schoolId]);
        if ($learner === null) {
            return 0;
        }
        $enrolments = $this->ids('SELECT id FROM enrolments WHERE school_id = ? AND learner_id = ?', [$schoolId, $learnerId]);
        $payments = $this->ids('SELECT id FROM payments WHERE school_id = ? AND enrolment_id IN ' . self::in($enrolments), [$schoolId, ...$enrolments]);
        $lessons = $this->ids('SELECT id FROM lessons WHERE school_id = ? AND enrolment_id IN ' . self::in($enrolments), [$schoolId, ...$enrolments]);
        $links = $this->ids('SELECT id FROM learner_links WHERE school_id = ? AND learner_id = ?', [$schoolId, $learnerId]);
        $changed = 0;

        $changed += $this->db->run(
            "UPDATE learners SET first_name = ?, middle_name = NULL, last_name = ?, phone = '', email = NULL, gender_id = NULL,
                    id_document_type_id = NULL, id_number = NULL, date_of_birth = NULL, provisional_licence_no = NULL, provisional_expires_on = NULL,
                    guardian_first_name = NULL, guardian_middle_name = NULL, guardian_last_name = NULL, guardian_phone = NULL,
                    guardian_relationship_id = NULL, address = NULL, next_of_kin_name = NULL, next_of_kin_phone = NULL,
                    next_of_kin_relationship_id = NULL, notes = NULL, erased_at = ?, erased_by_user_id = ?, erase_reason = ?,
                    deleted_at = COALESCE(deleted_at, ?), updated_at = ?
              WHERE id = ? AND school_id = ?",
            [self::ERASED_FIRST, self::ERASED_LAST, $now, $userId, mb_substr($reason, 0, 255), $now, $now, $learnerId, $schoolId],
        )->rowCount();
        $changed += $this->db->run('UPDATE payments SET note = NULL, updated_at = ? WHERE school_id = ? AND id IN ' . self::in($payments), [$now, $schoolId, ...$payments])->rowCount();
        $changed += $this->db->run(
            "UPDATE mpesa_callbacks SET phone = NULL, payer_name = NULL, payload = '{\"erased\":true}', updated_at = ? WHERE school_id = ? AND payment_id IN " . self::in($payments),
            [$now, $schoolId, ...$payments],
        )->rowCount();
        $changed += $this->db->run("UPDATE mpesa_stk_requests SET phone = '', updated_at = ? WHERE school_id = ? AND enrolment_id IN " . self::in($enrolments), [$now, $schoolId, ...$enrolments])->rowCount();
        $changed += $this->db->run('UPDATE lessons SET note = NULL, updated_at = ? WHERE school_id = ? AND id IN ' . self::in($lessons), [$now, $schoolId, ...$lessons])->rowCount();
        $changed += $this->db->run('UPDATE learner_links SET deleted_at = COALESCE(deleted_at, ?), updated_at = ? WHERE school_id = ? AND learner_id = ?', [$now, $now, $schoolId, $learnerId])->rowCount();

        // Messages about the learner, found by what they were about.
        $subjects = ['enrolment' => $enrolments, 'payment' => $payments, 'lesson' => $lessons, 'learner_link' => $links];
        foreach ($subjects as $type => $ids) {
            $changed += $this->db->run(
                "UPDATE sms_log SET phone = '', message = ?, masked_message = NULL, updated_at = ? WHERE school_id = ? AND subject_type = ? AND subject_id IN " . self::in($ids),
                [self::ERASED_TEXT, $now, $schoolId, $type, ...$ids],
            )->rowCount();
        }
        // Other messages to the learner's phone, unless someone else in the school still uses that number.
        $phone = (string) $learner['phone'];
        $shared = (int) $this->db->value('SELECT COUNT(*) FROM learners WHERE school_id = ? AND phone = ? AND id <> ? AND erased_at IS NULL', [$schoolId, $phone, $learnerId])
            + (int) $this->db->value('SELECT COUNT(*) FROM users WHERE school_id = ? AND phone = ?', [$schoolId, $phone]);
        if ($phone !== '' && $shared === 0) {
            $changed += $this->db->run(
                "UPDATE sms_log SET phone = '', message = ?, masked_message = NULL, updated_at = ? WHERE school_id = ? AND phone = ?",
                [self::ERASED_TEXT, $now, $schoolId, $phone],
            )->rowCount();
        }
        // Audit entries kept their before and after values; the entries stay, the values go.
        $audit = ['learner' => [$learnerId], 'enrolment' => $enrolments, 'payment' => $payments, 'lesson' => $lessons];
        foreach ($audit as $type => $ids) {
            $changed += $this->db->run(
                'UPDATE audit_log SET details = NULL WHERE school_id = ? AND subject_type = ? AND details IS NOT NULL AND subject_id IN ' . self::in($ids),
                [$schoolId, $type, ...$ids],
            )->rowCount();
        }
        return $changed;
    }

    /** @return list<int> learners of a school not erased yet */
    public function learnerIdsForSchool(int $schoolId): array
    {
        return $this->ids('SELECT id FROM learners WHERE school_id = ? AND erased_at IS NULL', [$schoolId]);
    }

    /**
     * Blanks a closed school's staff, instructors and leftover messages, and blanks its M-Pesa keys.
     * Users are soft-deleted with no sign-in left; invoices and payments to the platform stay.
     */
    public function eraseStaffAndSettingsForSchool(int $schoolId, string $now): int
    {
        $changed = 0;
        // Phones and emails are unique across schools, so each erased user gets a placeholder of its own.
        $changed += $this->db->run(
            "UPDATE users SET first_name = 'Former', middle_name = NULL, last_name = 'staff', phone = CONCAT('erased-', id), email = NULL,
                    password_hash = '', is_active = 0, access_version = access_version + 1, marketing_opt_in = 0,
                    erased_at = ?, deleted_at = COALESCE(deleted_at, ?), updated_at = ?
              WHERE school_id = ? AND erased_at IS NULL",
            [$now, $now, $now, $schoolId],
        )->rowCount();
        $changed += $this->db->run('UPDATE instructors SET licence_no = NULL, updated_at = ? WHERE school_id = ?', [$now, $schoolId])->rowCount();
        $changed += $this->db->run("UPDATE sms_log SET phone = '', message = ?, masked_message = NULL, updated_at = ? WHERE school_id = ? AND message <> ?", [self::ERASED_TEXT, $now, $schoolId, self::ERASED_TEXT])->rowCount();
        $changed += $this->db->run(
            "UPDATE mpesa_callbacks SET phone = NULL, payer_name = NULL, payload = '{\"erased\":true}', updated_at = ? WHERE school_id = ? AND (phone IS NOT NULL OR payer_name IS NOT NULL OR payload <> '{\"erased\":true}')",
            [$now, $schoolId],
        )->rowCount();
        // Keys are blanked and the row soft-deleted, so callbacks already received still point at something.
        $changed += $this->db->run(
            "UPDATE mpesa_credentials SET consumer_key_enc = '', consumer_secret_enc = '', passkey_enc = NULL, callback_token_enc = '',
                    callback_token_hash = SHA2(UUID(), 256), is_active = 0, deleted_at = COALESCE(deleted_at, ?), updated_at = ?
              WHERE school_id = ?",
            [$now, $now, $schoolId],
        )->rowCount();
        $changed += $this->db->run('UPDATE audit_log SET details = NULL, ip_address = NULL WHERE school_id = ?', [$schoolId])->rowCount();
        $changed += $this->db->run('UPDATE schools SET phone = NULL, email = NULL, data_erased_at = ?, updated_at = ? WHERE id = ?', [$now, $now, $schoolId])->rowCount();
        return $changed;
    }

    /** @param array<int, mixed> $params @return list<int> */
    private function ids(string $sql, array $params): array
    {
        return array_map('intval', array_column($this->db->all($sql, $params), 'id'));
    }

    /** "(?, ?, ?)" for a list of ids, or "(NULL)" for none, which matches nothing. @param list<int> $ids */
    private static function in(array $ids): string
    {
        return $ids === [] ? '(NULL)' : '(' . implode(', ', array_fill(0, count($ids), '?')) . ')';
    }
}

-- Phase 4 (Compliance and reports): expiry and instructor-count alerts.
-- Lookup tables instead of ENUMs. See docs/13-compliance-and-reports.md.

-- What an alert is about: insurance, inspection, instructor licence, school licence, instructor count
CREATE TABLE IF NOT EXISTS alert_types (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY alert_types_code_unique (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per thing and date that needs action (an expiry within 30 days, or a branch short of
-- instructors). subject_type is vehicle, instructor, school or branch. due_on is the expiry date;
-- it is NULL for instructor-count alerts. resolved_by_user_id NULL with resolved_at set means
-- the alert closed by itself (renewed, deleted, or enough instructors again).
CREATE TABLE IF NOT EXISTS alerts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NULL,
    alert_type_id SMALLINT UNSIGNED NOT NULL,
    subject_type VARCHAR(30) NOT NULL,
    subject_id INT UNSIGNED NOT NULL,
    subject_label VARCHAR(150) NOT NULL,
    due_on DATE NULL,
    opened_at DATETIME NOT NULL,
    first_notice_sent_at DATETIME NULL,
    final_notice_sent_at DATETIME NULL,
    resolved_at DATETIME NULL,
    resolved_by_user_id INT UNSIGNED NULL,
    resolution_note VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    KEY alerts_school_open_idx (school_id, resolved_at, due_on),
    KEY alerts_school_subject_idx (school_id, subject_type, subject_id),
    KEY alerts_school_branch_idx (school_id, branch_id),
    CONSTRAINT alerts_school_fk FOREIGN KEY (school_id) REFERENCES schools (id),
    CONSTRAINT alerts_branch_fk FOREIGN KEY (branch_id) REFERENCES branches (id),
    CONSTRAINT alerts_type_fk FOREIGN KEY (alert_type_id) REFERENCES alert_types (id),
    CONSTRAINT alerts_resolved_by_fk FOREIGN KEY (resolved_by_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A message that carries a secret (a learner link or one-time code) is kept in full only until
-- it leaves. masked_message replaces message once it is sent or has failed for good, whether it
-- left at once or later from the SMS queue.
ALTER TABLE sms_log ADD COLUMN masked_message TEXT NULL AFTER message;

-- Payments per day for the daily cash report and the trends.
CREATE INDEX payment_refunds_school_refunded_idx ON payment_refunds (school_id, refunded_at);
CREATE INDEX enrolments_school_created_idx ON enrolments (school_id, created_at);

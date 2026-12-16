-- Phase 5 (Self-serve): public sign-up confirmed by an SMS code, and the set-up checklist.
-- A sign-up holds the owner's details until the code is right; only then is the school made.
-- See docs/14-self-serve-and-billing.md.
CREATE TABLE IF NOT EXISTS signups (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_name VARCHAR(120) NOT NULL,
    town VARCHAR(80) NULL,
    plan_id SMALLINT UNSIGNED NOT NULL,
    first_name VARCHAR(80) NOT NULL,
    middle_name VARCHAR(80) NULL,
    last_name VARCHAR(80) NOT NULL,
    phone VARCHAR(12) NOT NULL,
    email VARCHAR(190) NULL,
    password_hash VARCHAR(255) NOT NULL,
    code_hash VARCHAR(255) NULL,
    code_expires_at DATETIME NULL,
    code_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    codes_sent TINYINT UNSIGNED NOT NULL DEFAULT 0,
    last_code_sent_at DATETIME NULL,
    ip VARCHAR(45) NULL,
    completed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY signups_phone_idx (phone, created_at),
    KEY signups_ip_idx (ip, created_at),
    CONSTRAINT signups_plan_fk FOREIGN KEY (plan_id) REFERENCES plans (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- When the owner finished (or skipped) the set-up checklist. NULL shows the checklist on the dashboard.
ALTER TABLE schools ADD COLUMN setup_completed_at DATETIME NULL AFTER suspended_by_billing;
-- Schools that already run are past set-up.
UPDATE schools SET setup_completed_at = created_at WHERE setup_completed_at IS NULL;

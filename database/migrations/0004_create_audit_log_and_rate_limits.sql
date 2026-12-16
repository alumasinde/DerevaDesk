-- Audit trail of changes that matter, and counters for rate limits (login, public forms).

CREATE TABLE IF NOT EXISTS audit_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NULL,
    user_id INT UNSIGNED NULL,
    audit_action_id SMALLINT UNSIGNED NOT NULL,
    subject_type VARCHAR(50) NOT NULL,
    subject_id BIGINT UNSIGNED NULL,
    details TEXT NULL,
    ip_address VARCHAR(45) NULL,
    at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    KEY audit_log_school_idx (school_id, at),
    KEY audit_log_subject_idx (school_id, subject_type, subject_id),
    CONSTRAINT audit_log_school_fk FOREIGN KEY (school_id) REFERENCES schools (id),
    CONSTRAINT audit_log_user_fk FOREIGN KEY (user_id) REFERENCES users (id),
    CONSTRAINT audit_log_action_fk FOREIGN KEY (audit_action_id) REFERENCES audit_actions (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_limits (
    rate_key VARCHAR(191) NOT NULL PRIMARY KEY,
    hits INT UNSIGNED NOT NULL DEFAULT 0,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY rate_limits_expires_idx (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

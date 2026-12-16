-- Privacy and consent: which terms each school accepted, guardian consent for learners under 18,
-- erasing a learner, an owner closing the school's account, and a marketing choice for users.
-- See docs/15-privacy-and-consent.md.

-- The legal documents a school accepts: the terms of service and the privacy policy.
CREATE TABLE IF NOT EXISTS legal_document_types (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY legal_document_types_code_unique (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who a learner's guardian is to them: parent, guardian, other relative.
CREATE TABLE IF NOT EXISTS guardian_relationships (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY guardian_relationships_code_unique (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per document a person accepted for a school: the version, when and from where.
-- Sign-up writes the first two; an owner accepting a newer version adds more. Rows are never changed.
CREATE TABLE IF NOT EXISTS legal_acceptances (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    legal_document_type_id SMALLINT UNSIGNED NOT NULL,
    version VARCHAR(40) NOT NULL,
    accepted_at DATETIME NOT NULL,
    ip VARCHAR(45) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    KEY legal_acceptances_school_idx (school_id, legal_document_type_id, accepted_at),
    CONSTRAINT legal_acceptances_school_fk FOREIGN KEY (school_id) REFERENCES schools (id),
    CONSTRAINT legal_acceptances_user_fk FOREIGN KEY (user_id) REFERENCES users (id),
    CONSTRAINT legal_acceptances_type_fk FOREIGN KEY (legal_document_type_id) REFERENCES legal_document_types (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The versions the owner ticked on the sign-up form, copied to legal_acceptances once the code is right.
ALTER TABLE signups ADD COLUMN terms_version VARCHAR(40) NULL AFTER password_hash;
ALTER TABLE signups ADD COLUMN privacy_version VARCHAR(40) NULL AFTER terms_version;
ALTER TABLE signups ADD COLUMN terms_accepted_at DATETIME NULL AFTER privacy_version;
ALTER TABLE signups ADD COLUMN marketing_opt_in TINYINT(1) NOT NULL DEFAULT 0 AFTER terms_accepted_at;

-- Product news and offers: off unless the person turns it on. Anything that sends marketing
-- must pick only users with marketing_opt_in = 1.
ALTER TABLE users ADD COLUMN marketing_opt_in TINYINT(1) NOT NULL DEFAULT 0 AFTER last_login_at;
ALTER TABLE users ADD COLUMN marketing_opt_in_changed_at DATETIME NULL AFTER marketing_opt_in;
ALTER TABLE users ADD COLUMN erased_at DATETIME NULL AFTER marketing_opt_in_changed_at;

-- A parent or guardian for a learner under 18, and when the school recorded their consent.
ALTER TABLE learners ADD COLUMN guardian_first_name VARCHAR(60) NULL AFTER provisional_expires_on;
ALTER TABLE learners ADD COLUMN guardian_middle_name VARCHAR(60) NULL AFTER guardian_first_name;
ALTER TABLE learners ADD COLUMN guardian_last_name VARCHAR(60) NULL AFTER guardian_middle_name;
ALTER TABLE learners ADD COLUMN guardian_phone VARCHAR(15) NULL AFTER guardian_last_name;
ALTER TABLE learners ADD COLUMN guardian_relationship_id SMALLINT UNSIGNED NULL AFTER guardian_phone;
ALTER TABLE learners ADD COLUMN guardian_consent_at DATETIME NULL AFTER guardian_relationship_id;
ALTER TABLE learners ADD COLUMN guardian_consent_by_user_id INT UNSIGNED NULL AFTER guardian_consent_at;
ALTER TABLE learners ADD CONSTRAINT learners_guardian_relationship_fk FOREIGN KEY (guardian_relationship_id) REFERENCES guardian_relationships (id);
ALTER TABLE learners ADD CONSTRAINT learners_guardian_consent_by_fk FOREIGN KEY (guardian_consent_by_user_id) REFERENCES users (id);

-- Erasing a learner blanks their personal details for good and keeps the money records.
ALTER TABLE learners ADD COLUMN erased_at DATETIME NULL AFTER deleted_at;
ALTER TABLE learners ADD COLUMN erased_by_user_id INT UNSIGNED NULL AFTER erased_at;
ALTER TABLE learners ADD COLUMN erase_reason VARCHAR(255) NULL AFTER erased_by_user_id;
ALTER TABLE learners ADD CONSTRAINT learners_erased_by_fk FOREIGN KEY (erased_by_user_id) REFERENCES users (id);

-- The owner closing the school's account, and when the retention job erased its people's details.
ALTER TABLE schools ADD COLUMN closed_at DATETIME NULL AFTER delete_reason;
ALTER TABLE schools ADD COLUMN closed_by_user_id INT UNSIGNED NULL AFTER closed_at;
ALTER TABLE schools ADD COLUMN close_reason VARCHAR(255) NULL AFTER closed_by_user_id;
ALTER TABLE schools ADD COLUMN data_erased_at DATETIME NULL AFTER close_reason;
ALTER TABLE schools ADD CONSTRAINT schools_closed_by_fk FOREIGN KEY (closed_by_user_id) REFERENCES users (id);

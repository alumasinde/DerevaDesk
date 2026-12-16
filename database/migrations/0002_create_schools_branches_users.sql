-- Tenants (schools), their branches, people who log in, per-school settings and counters.
-- Times are DATETIME in UTC; organisations keep a plain `name`, people have split names.

CREATE TABLE IF NOT EXISTS schools (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(150) NOT NULL,
    slug VARCHAR(63) NOT NULL,
    ntsa_licence_no VARCHAR(50) NULL,
    licence_expires_on DATE NULL,
    plan_id SMALLINT UNSIGNED NULL,
    school_status_id SMALLINT UNSIGNED NOT NULL,
    trial_ends_on DATE NULL,
    phone VARCHAR(15) NULL,
    email VARCHAR(191) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY schools_slug_unique (slug),
    KEY schools_status_idx (school_status_id),
    CONSTRAINT schools_plan_fk FOREIGN KEY (plan_id) REFERENCES plans (id),
    CONSTRAINT schools_status_fk FOREIGN KEY (school_status_id) REFERENCES school_statuses (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS branches (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    name VARCHAR(100) NOT NULL,
    town VARCHAR(100) NULL,
    phone VARCHAR(15) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    KEY branches_school_idx (school_id, deleted_at, name),
    CONSTRAINT branches_school_fk FOREIGN KEY (school_id) REFERENCES schools (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- school_id is NULL for platform staff (the DerevaDesk team).
CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NULL,
    first_name VARCHAR(60) NOT NULL,
    middle_name VARCHAR(60) NULL,
    last_name VARCHAR(60) NOT NULL,
    phone VARCHAR(15) NOT NULL,
    email VARCHAR(191) NULL,
    password_hash VARCHAR(255) NOT NULL,
    must_change_password TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    access_version INT UNSIGNED NOT NULL DEFAULT 1,
    last_login_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY users_phone_unique (phone),
    UNIQUE KEY users_email_unique (email),
    KEY users_school_idx (school_id, deleted_at, last_name, first_name),
    CONSTRAINT users_school_fk FOREIGN KEY (school_id) REFERENCES schools (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- School settings (receipt footer, learner number prefix ...). Empty values fall back to .env.
CREATE TABLE IF NOT EXISTS settings (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    setting_key VARCHAR(100) NOT NULL,
    value TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY settings_school_key_unique (school_id, setting_key),
    CONSTRAINT settings_school_fk FOREIGN KEY (school_id) REFERENCES schools (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-school running numbers (learner numbers, receipt numbers), taken with SELECT ... FOR UPDATE.
CREATE TABLE IF NOT EXISTS school_counters (
    school_id INT UNSIGNED NOT NULL,
    counter_key VARCHAR(50) NOT NULL,
    next_value INT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (school_id, counter_key),
    CONSTRAINT school_counters_school_fk FOREIGN KEY (school_id) REFERENCES schools (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

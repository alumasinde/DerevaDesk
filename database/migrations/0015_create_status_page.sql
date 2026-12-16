-- Phase 5 (Self-serve): the public status page at /status.
-- A sample of each part every few minutes (for the uptime bars) and incidents that
-- platform staff post. See docs/14-self-serve-and-billing.md.

-- Parts of the service shown on the status page: app, mpesa, sms
CREATE TABLE IF NOT EXISTS status_components (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY status_components_code_unique (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- How a part is doing: ok, degraded, down
CREATE TABLE IF NOT EXISTS status_levels (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY status_levels_code_unique (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Where an incident stands: investigating, identified, monitoring, resolved
CREATE TABLE IF NOT EXISTS status_incident_states (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY status_incident_states_code_unique (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One reading of one part, taken by the status job.
CREATE TABLE IF NOT EXISTS status_samples (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    status_component_id SMALLINT UNSIGNED NOT NULL,
    status_level_id SMALLINT UNSIGNED NOT NULL,
    sampled_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY status_samples_component_idx (status_component_id, sampled_at),
    CONSTRAINT status_samples_component_fk FOREIGN KEY (status_component_id) REFERENCES status_components (id),
    CONSTRAINT status_samples_level_fk FOREIGN KEY (status_level_id) REFERENCES status_levels (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A problem platform staff tell the public about. No component means the whole service.
CREATE TABLE IF NOT EXISTS status_incidents (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(150) NOT NULL,
    body TEXT NOT NULL,
    status_component_id SMALLINT UNSIGNED NULL,
    status_level_id SMALLINT UNSIGNED NOT NULL,
    status_incident_state_id SMALLINT UNSIGNED NOT NULL,
    started_at DATETIME NOT NULL,
    resolved_at DATETIME NULL,
    created_by_user_id INT UNSIGNED NULL,
    updated_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    KEY status_incidents_open_idx (resolved_at, started_at),
    CONSTRAINT status_incidents_component_fk FOREIGN KEY (status_component_id) REFERENCES status_components (id),
    CONSTRAINT status_incidents_level_fk FOREIGN KEY (status_level_id) REFERENCES status_levels (id),
    CONSTRAINT status_incidents_state_fk FOREIGN KEY (status_incident_state_id) REFERENCES status_incident_states (id),
    CONSTRAINT status_incidents_created_by_fk FOREIGN KEY (created_by_user_id) REFERENCES users (id),
    CONSTRAINT status_incidents_updated_by_fk FOREIGN KEY (updated_by_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

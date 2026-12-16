-- Phase 5 (Self-serve): notes platform staff keep about a school (calls, fixes, promises).
-- Seen only in the platform portal, never by the school. See docs/14-self-serve-and-billing.md.
CREATE TABLE IF NOT EXISTS support_notes (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    body TEXT NOT NULL,
    created_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    KEY support_notes_school_idx (school_id, created_at),
    CONSTRAINT support_notes_school_fk FOREIGN KEY (school_id) REFERENCES schools (id),
    CONSTRAINT support_notes_user_fk FOREIGN KEY (created_by_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

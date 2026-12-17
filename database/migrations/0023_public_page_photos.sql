-- 0023_public_page_photos.sql
-- Photo gallery for the public school page (docs/16): files live under
-- storage/uploads/public/{school_id}/ and are served through the app, so
-- nothing executable ever lands in the webroot.

CREATE TABLE IF NOT EXISTS school_public_photos (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    file_name VARCHAR(80) NOT NULL,
    caption VARCHAR(120) NOT NULL DEFAULT '',
    sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY school_public_photos_file_unique (school_id, file_name),
    KEY school_public_photos_school (school_id),
    CONSTRAINT school_public_photos_school_fk FOREIGN KEY (school_id) REFERENCES schools (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

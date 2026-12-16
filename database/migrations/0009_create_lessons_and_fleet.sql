-- Phase 3 (Lessons and fleet): cars, instructors, lessons and the learner link.
-- Lookup tables instead of ENUMs. See docs/12-lessons-and-fleet.md.

-- Kind of lesson: practical, theory, mock test
CREATE TABLE IF NOT EXISTS lesson_types (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY lesson_types_code_unique (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Where a lesson stands: booked, done, missed, cancelled
CREATE TABLE IF NOT EXISTS lesson_statuses (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY lesson_statuses_code_unique (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Training cars. Plate is stored as shown ("KDA 123A"); unique among live cars, checked in the service.
CREATE TABLE IF NOT EXISTS vehicles (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NOT NULL,
    plate VARCHAR(20) NOT NULL,
    licence_class_id SMALLINT UNSIGNED NOT NULL,
    make_model VARCHAR(100) NULL,
    insurance_expires_on DATE NULL,
    inspection_expires_on DATE NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    KEY vehicles_school_branch_idx (school_id, branch_id),
    KEY vehicles_school_plate_idx (school_id, plate),
    CONSTRAINT vehicles_school_fk FOREIGN KEY (school_id) REFERENCES schools (id),
    CONSTRAINT vehicles_branch_fk FOREIGN KEY (branch_id) REFERENCES branches (id),
    CONSTRAINT vehicles_class_fk FOREIGN KEY (licence_class_id) REFERENCES licence_classes (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A staff member who gives lessons, with their NTSA instructor licence.
CREATE TABLE IF NOT EXISTS instructors (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NOT NULL,
    licence_no VARCHAR(50) NULL,
    licence_expires_on DATE NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    KEY instructors_school_branch_idx (school_id, branch_id),
    KEY instructors_user_idx (user_id),
    CONSTRAINT instructors_school_fk FOREIGN KEY (school_id) REFERENCES schools (id),
    CONSTRAINT instructors_user_fk FOREIGN KEY (user_id) REFERENCES users (id),
    CONSTRAINT instructors_branch_fk FOREIGN KEY (branch_id) REFERENCES branches (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Licence classes an instructor may teach.
CREATE TABLE IF NOT EXISTS instructor_licence_classes (
    instructor_id INT UNSIGNED NOT NULL,
    licence_class_id SMALLINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (instructor_id, licence_class_id),
    KEY instructor_classes_class_idx (licence_class_id),
    CONSTRAINT instructor_classes_instructor_fk FOREIGN KEY (instructor_id) REFERENCES instructors (id),
    CONSTRAINT instructor_classes_class_fk FOREIGN KEY (licence_class_id) REFERENCES licence_classes (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lessons. Times in UTC. vehicle_id is NULL for theory lessons.
CREATE TABLE IF NOT EXISTS lessons (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NOT NULL,
    enrolment_id INT UNSIGNED NOT NULL,
    instructor_id INT UNSIGNED NOT NULL,
    vehicle_id INT UNSIGNED NULL,
    lesson_type_id SMALLINT UNSIGNED NOT NULL,
    lesson_status_id SMALLINT UNSIGNED NOT NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    note VARCHAR(500) NULL,
    booked_by_user_id INT UNSIGNED NULL,
    completed_at DATETIME NULL,
    completed_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    KEY lessons_instructor_starts_idx (instructor_id, starts_at),
    KEY lessons_vehicle_starts_idx (vehicle_id, starts_at),
    KEY lessons_school_starts_idx (school_id, starts_at),
    KEY lessons_enrolment_idx (enrolment_id, starts_at),
    CONSTRAINT lessons_school_fk FOREIGN KEY (school_id) REFERENCES schools (id),
    CONSTRAINT lessons_branch_fk FOREIGN KEY (branch_id) REFERENCES branches (id),
    CONSTRAINT lessons_enrolment_fk FOREIGN KEY (enrolment_id) REFERENCES enrolments (id),
    CONSTRAINT lessons_instructor_fk FOREIGN KEY (instructor_id) REFERENCES instructors (id),
    CONSTRAINT lessons_vehicle_fk FOREIGN KEY (vehicle_id) REFERENCES vehicles (id),
    CONSTRAINT lessons_type_fk FOREIGN KEY (lesson_type_id) REFERENCES lesson_types (id),
    CONSTRAINT lessons_status_fk FOREIGN KEY (lesson_status_id) REFERENCES lesson_statuses (id),
    CONSTRAINT lessons_booked_by_fk FOREIGN KEY (booked_by_user_id) REFERENCES users (id),
    CONSTRAINT lessons_completed_by_fk FOREIGN KEY (completed_by_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Signed link a learner opens from SMS. Only hashes are stored: the token in the
-- URL and the one-time code sent by SMS. A newer link soft-deletes the older ones.
CREATE TABLE IF NOT EXISTS learner_links (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    learner_id INT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    code_hash VARCHAR(255) NULL,
    code_expires_at DATETIME NULL,
    code_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    verified_at DATETIME NULL,
    last_used_at DATETIME NULL,
    sent_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY learner_links_token_unique (token_hash),
    KEY learner_links_learner_idx (school_id, learner_id),
    CONSTRAINT learner_links_school_fk FOREIGN KEY (school_id) REFERENCES schools (id),
    CONSTRAINT learner_links_learner_fk FOREIGN KEY (learner_id) REFERENCES learners (id),
    CONSTRAINT learner_links_user_fk FOREIGN KEY (sent_by_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

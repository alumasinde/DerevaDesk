-- Course lesson plans: rule flags on lesson types, per-type lesson counts on
-- courses, per-licence-class plan defaults and the extra-lesson flag.
-- See docs/12-lessons-and-fleet.md#lesson-types-and-course-plans.

-- Rule flags on the lesson type, so booking rules are flag-driven and a new
-- type needs no code change.
ALTER TABLE lesson_types ADD COLUMN needs_vehicle TINYINT(1) NOT NULL DEFAULT 1 AFTER description;
ALTER TABLE lesson_types ADD COLUMN needs_pdl TINYINT(1) NOT NULL DEFAULT 0 AFTER needs_vehicle;
ALTER TABLE lesson_types ADD COLUMN counts_toward_course TINYINT(1) NOT NULL DEFAULT 1 AFTER needs_pdl;

UPDATE lesson_types SET needs_vehicle = 0 WHERE code = 'theory';
UPDATE lesson_types SET needs_pdl = 1 WHERE code IN ('practical', 'mock_test');
UPDATE lesson_types SET counts_toward_course = 0 WHERE code = 'mock_test';

-- One row per lesson type a course includes. The course's total is the sum of
-- rows whose type counts toward the course, kept in courses.lessons.
CREATE TABLE IF NOT EXISTS course_lesson_plans (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    course_id INT UNSIGNED NOT NULL,
    lesson_type_id SMALLINT UNSIGNED NOT NULL,
    lesson_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    minutes_per_lesson SMALLINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY course_lesson_plans_course_type_unique (course_id, lesson_type_id),
    KEY course_lesson_plans_school_idx (school_id),
    CONSTRAINT course_lesson_plans_school_fk FOREIGN KEY (school_id) REFERENCES schools (id),
    CONSTRAINT course_lesson_plans_course_fk FOREIGN KEY (course_id) REFERENCES courses (id),
    CONSTRAINT course_lesson_plans_type_fk FOREIGN KEY (lesson_type_id) REFERENCES lesson_types (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Suggested lesson mix per licence class: a platform table (no school_id) that
-- fills a new course's plan; schools then edit their own plan rows.
CREATE TABLE IF NOT EXISTS licence_class_lesson_defaults (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    licence_class_id SMALLINT UNSIGNED NOT NULL,
    lesson_type_id SMALLINT UNSIGNED NOT NULL,
    lesson_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY licence_class_lesson_defaults_class_type_unique (licence_class_id, lesson_type_id),
    CONSTRAINT licence_class_lesson_defaults_class_fk FOREIGN KEY (licence_class_id) REFERENCES licence_classes (id),
    CONSTRAINT licence_class_lesson_defaults_type_fk FOREIGN KEY (lesson_type_id) REFERENCES lesson_types (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A lesson taken past the course plan is a billable extra.
ALTER TABLE lessons ADD COLUMN is_extra TINYINT(1) NOT NULL DEFAULT 0 AFTER note;

-- Backfill: the old flat lesson count becomes one practical row, which keeps
-- "30 lessons" meaning the driving lessons it already meant.
INSERT INTO course_lesson_plans (school_id, course_id, lesson_type_id, lesson_count, created_at, updated_at)
SELECT c.school_id, c.id, lt.id, c.lessons, NOW(), NOW()
  FROM courses c
  JOIN lesson_types lt ON lt.code = 'practical'
 WHERE c.lessons > 0;

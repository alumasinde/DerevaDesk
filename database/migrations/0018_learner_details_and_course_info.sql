-- A fuller student record: home address, next of kin for emergencies and staff notes.
-- Courses get a description and a typical duration. See docs/17-learner-details.md.

-- Who a learner's next of kin is to them: the person the school calls in an emergency.
CREATE TABLE IF NOT EXISTS next_of_kin_relationships (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY next_of_kin_relationships_code_unique (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE learners ADD COLUMN address VARCHAR(160) NULL AFTER provisional_expires_on;
ALTER TABLE learners ADD COLUMN next_of_kin_name VARCHAR(120) NULL AFTER address;
ALTER TABLE learners ADD COLUMN next_of_kin_phone VARCHAR(15) NULL AFTER next_of_kin_name;
ALTER TABLE learners ADD COLUMN next_of_kin_relationship_id SMALLINT UNSIGNED NULL AFTER next_of_kin_phone;
ALTER TABLE learners ADD COLUMN notes TEXT NULL AFTER next_of_kin_relationship_id;
ALTER TABLE learners ADD CONSTRAINT learners_kin_relationship_fk FOREIGN KEY (next_of_kin_relationship_id) REFERENCES next_of_kin_relationships (id);

ALTER TABLE courses ADD COLUMN description VARCHAR(500) NULL AFTER name;
ALTER TABLE courses ADD COLUMN weeks SMALLINT UNSIGNED NULL AFTER theory_hours;

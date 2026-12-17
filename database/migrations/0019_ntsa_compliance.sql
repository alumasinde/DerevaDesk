-- NTSA compliance detail: instructor credentials, school registration fields,
-- vehicle safety-gear checks, payment fee types, incidents and mock-test scores.

-- What a payment is for: course fees stay tuition; money the school only passes
-- on (NTSA test fees, eCitizen charges) is tracked apart.
CREATE TABLE IF NOT EXISTS payment_fee_types (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY payment_fee_types_code_unique (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- How serious an incident was. Fatal accidents go to NTSA at once.
CREATE TABLE IF NOT EXISTS incident_severities (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY incident_severities_code_unique (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Instructor credentials beyond the licence: schooling, experience, DCI
-- clearance, NTSA training and medical fitness. Expiry dates feed alerts.
ALTER TABLE instructors ADD COLUMN kcse_grade VARCHAR(10) NULL AFTER licence_expires_on;
ALTER TABLE instructors ADD COLUMN experience_years SMALLINT UNSIGNED NULL AFTER kcse_grade;
ALTER TABLE instructors ADD COLUMN ntsa_training_no VARCHAR(50) NULL AFTER experience_years;
ALTER TABLE instructors ADD COLUMN dci_clearance_expires_on DATE NULL AFTER ntsa_training_no;
ALTER TABLE instructors ADD COLUMN medical_fitness_expires_on DATE NULL AFTER dci_clearance_expires_on;

-- School registration detail: KRA PIN, certificate number, directors and the
-- printed-licence check NTSA asks for at inspection.
ALTER TABLE schools ADD COLUMN kra_pin VARCHAR(20) NULL AFTER licence_expires_on;
ALTER TABLE schools ADD COLUMN registration_cert_no VARCHAR(50) NULL AFTER kra_pin;
ALTER TABLE schools ADD COLUMN directors_info TEXT NULL AFTER registration_cert_no;
ALTER TABLE schools ADD COLUMN licence_displayed TINYINT(1) NOT NULL DEFAULT 0 AFTER directors_info;

-- Mock-test score as a percentage, set when the lesson is marked done.
ALTER TABLE lessons ADD COLUMN score SMALLINT UNSIGNED NULL AFTER note;

ALTER TABLE payments ADD COLUMN fee_type_id SMALLINT UNSIGNED NULL AFTER payment_method_id;
ALTER TABLE payments ADD CONSTRAINT payments_fee_type_fk FOREIGN KEY (fee_type_id) REFERENCES payment_fee_types (id);

-- A dated safety-gear checklist per training car. NTSA inspects for dual
-- controls, working lights, belts, an extinguisher of at least 1 kg, a first
-- aid kit and the "driver under instruction" signage.
CREATE TABLE IF NOT EXISTS vehicle_safety_checks (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    vehicle_id INT UNSIGNED NOT NULL,
    dual_controls TINYINT(1) NOT NULL DEFAULT 0,
    mirrors TINYINT(1) NOT NULL DEFAULT 0,
    lights TINYINT(1) NOT NULL DEFAULT 0,
    belts_headrests TINYINT(1) NOT NULL DEFAULT 0,
    fire_extinguisher TINYINT(1) NOT NULL DEFAULT 0,
    first_aid_kit TINYINT(1) NOT NULL DEFAULT 0,
    signage TINYINT(1) NOT NULL DEFAULT 0,
    branding TINYINT(1) NOT NULL DEFAULT 0,
    notes VARCHAR(500) NULL,
    checked_on DATE NOT NULL,
    checked_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    KEY vehicle_checks_vehicle_idx (vehicle_id, checked_on),
    CONSTRAINT vehicle_checks_school_fk FOREIGN KEY (school_id) REFERENCES schools (id),
    CONSTRAINT vehicle_checks_vehicle_fk FOREIGN KEY (vehicle_id) REFERENCES vehicles (id),
    CONSTRAINT vehicle_checks_user_fk FOREIGN KEY (checked_by_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Accident and incident log per branch.
CREATE TABLE IF NOT EXISTS incidents (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NOT NULL,
    vehicle_id INT UNSIGNED NULL,
    instructor_id INT UNSIGNED NULL,
    learner_id INT UNSIGNED NULL,
    incident_severity_id SMALLINT UNSIGNED NOT NULL,
    occurred_on DATE NOT NULL,
    description VARCHAR(1000) NOT NULL,
    reported_to_ntsa TINYINT(1) NOT NULL DEFAULT 0,
    created_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    KEY incidents_school_idx (school_id, occurred_on),
    KEY incidents_branch_idx (branch_id),
    CONSTRAINT incidents_school_fk FOREIGN KEY (school_id) REFERENCES schools (id),
    CONSTRAINT incidents_branch_fk FOREIGN KEY (branch_id) REFERENCES branches (id),
    CONSTRAINT incidents_vehicle_fk FOREIGN KEY (vehicle_id) REFERENCES vehicles (id),
    CONSTRAINT incidents_instructor_fk FOREIGN KEY (instructor_id) REFERENCES instructors (id),
    CONSTRAINT incidents_learner_fk FOREIGN KEY (learner_id) REFERENCES learners (id),
    CONSTRAINT incidents_severity_fk FOREIGN KEY (incident_severity_id) REFERENCES incident_severities (id),
    CONSTRAINT incidents_user_fk FOREIGN KEY (created_by_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

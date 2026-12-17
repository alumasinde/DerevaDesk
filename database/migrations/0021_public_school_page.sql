-- The public school page: per-school page settings, online applications and
-- enquiries (docs/16-public-school-page.md). Plan flags switch on the deposit
-- flow and the trust sections; the page itself is on every plan.

-- Plan flags for the public page (recommended split, doc 16):
--   has_apply_pay: the apply-and-pay deposit flow (add-on for Starter)
--   has_trust_sections: pass rate and fleet numbers (Standard and up)
ALTER TABLE plans
    ADD COLUMN has_apply_pay TINYINT(1) NOT NULL DEFAULT 1 AFTER has_owner_dashboard,
    ADD COLUMN has_trust_sections TINYINT(1) NOT NULL DEFAULT 1 AFTER has_apply_pay;

UPDATE plans SET has_apply_pay = 0, has_trust_sections = 0 WHERE code = 'starter';

-- What a visitor's application is doing
CREATE TABLE IF NOT EXISTS online_application_statuses (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY online_app_statuses_code_unique (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Where an enquiry lead stands
CREATE TABLE IF NOT EXISTS online_enquiry_statuses (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY online_enquiry_statuses_code_unique (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per school: whether the page is live and how it looks. Created on
-- first save of the page settings; a missing row means the page is unpublished.
CREATE TABLE IF NOT EXISTS school_public_pages (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    is_published TINYINT(1) NOT NULL DEFAULT 0,
    primary_colour VARCHAR(7) NOT NULL DEFAULT '#1d4ed8',
    logo_path VARCHAR(191) NULL,
    requirements_text TEXT NULL,
    whatsapp_phone VARCHAR(15) NULL,
    show_pass_rate TINYINT(1) NOT NULL DEFAULT 0,
    show_fleet TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY school_public_pages_school_unique (school_id),
    CONSTRAINT school_public_pages_school_fk FOREIGN KEY (school_id) REFERENCES schools (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Applications from the public page. Nothing here touches learners or
-- enrolments until a clerk presses Admit (docs/16).
CREATE TABLE IF NOT EXISTS online_applications (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NOT NULL,
    course_id INT UNSIGNED NOT NULL,
    application_number VARCHAR(20) NOT NULL,
    first_name VARCHAR(60) NOT NULL,
    middle_name VARCHAR(60) NULL,
    last_name VARCHAR(60) NOT NULL,
    phone VARCHAR(15) NOT NULL,
    id_document_type_id SMALLINT UNSIGNED NULL,
    id_number VARCHAR(30) NULL,
    date_of_birth DATE NULL,
    guardian_first_name VARCHAR(60) NULL,
    guardian_middle_name VARCHAR(60) NULL,
    guardian_last_name VARCHAR(60) NULL,
    guardian_phone VARCHAR(15) NULL,
    guardian_relationship_id SMALLINT UNSIGNED NULL,
    online_application_status_id SMALLINT UNSIGNED NOT NULL,
    deposit_amount DECIMAL(12,2) NULL,
    paid_at DATETIME NULL,
    paid_amount DECIMAL(12,2) NULL,
    paid_mpesa_receipt VARCHAR(30) NULL,
    mpesa_stk_request_id INT UNSIGNED NULL,
    check_code_hash VARCHAR(255) NULL,
    check_code_expires_at DATETIME NULL,
    check_code_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    learner_id INT UNSIGNED NULL,
    enrolment_id INT UNSIGNED NULL,
    decided_by_user_id INT UNSIGNED NULL,
    decided_at DATETIME NULL,
    reject_reason VARCHAR(255) NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY online_applications_number_unique (school_id, application_number),
    KEY online_applications_school_branch_idx (school_id, branch_id, deleted_at),
    KEY online_applications_school_phone_idx (school_id, phone),
    KEY online_applications_school_status_idx (school_id, online_application_status_id),
    CONSTRAINT online_applications_school_fk FOREIGN KEY (school_id) REFERENCES schools (id),
    CONSTRAINT online_applications_branch_fk FOREIGN KEY (branch_id) REFERENCES branches (id),
    CONSTRAINT online_applications_course_fk FOREIGN KEY (course_id) REFERENCES courses (id),
    CONSTRAINT online_applications_id_type_fk FOREIGN KEY (id_document_type_id) REFERENCES id_document_types (id),
    CONSTRAINT online_applications_guardian_rel_fk FOREIGN KEY (guardian_relationship_id) REFERENCES guardian_relationships (id),
    CONSTRAINT online_applications_status_fk FOREIGN KEY (online_application_status_id) REFERENCES online_application_statuses (id),
    CONSTRAINT online_applications_stk_fk FOREIGN KEY (mpesa_stk_request_id) REFERENCES mpesa_stk_requests (id),
    CONSTRAINT online_applications_learner_fk FOREIGN KEY (learner_id) REFERENCES learners (id),
    CONSTRAINT online_applications_enrolment_fk FOREIGN KEY (enrolment_id) REFERENCES enrolments (id),
    CONSTRAINT online_applications_decided_fk FOREIGN KEY (decided_by_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Enquiry leads from the public page (no payment).
CREATE TABLE IF NOT EXISTS online_enquiries (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NOT NULL,
    course_id INT UNSIGNED NULL,
    first_name VARCHAR(60) NOT NULL,
    last_name VARCHAR(60) NOT NULL,
    phone VARCHAR(15) NOT NULL,
    message TEXT NULL,
    online_enquiry_status_id SMALLINT UNSIGNED NOT NULL,
    handled_by_user_id INT UNSIGNED NULL,
    handled_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    KEY online_enquiries_school_branch_idx (school_id, branch_id, deleted_at),
    KEY online_enquiries_school_status_idx (school_id, online_enquiry_status_id),
    CONSTRAINT online_enquiries_school_fk FOREIGN KEY (school_id) REFERENCES schools (id),
    CONSTRAINT online_enquiries_branch_fk FOREIGN KEY (branch_id) REFERENCES branches (id),
    CONSTRAINT online_enquiries_course_fk FOREIGN KEY (course_id) REFERENCES courses (id),
    CONSTRAINT online_enquiries_status_fk FOREIGN KEY (online_enquiry_status_id) REFERENCES online_enquiry_statuses (id),
    CONSTRAINT online_enquiries_handled_fk FOREIGN KEY (handled_by_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which courses and branches show on the public page (default off). courses.deposit
-- is the amount the public page asks up front; empty means no online pay for the course.
ALTER TABLE courses ADD COLUMN show_online TINYINT(1) NOT NULL DEFAULT 0 AFTER is_active;
ALTER TABLE courses ADD COLUMN deposit DECIMAL(12,2) NULL AFTER price;
ALTER TABLE branches ADD COLUMN show_online TINYINT(1) NOT NULL DEFAULT 0 AFTER is_active;

-- STK requests can now belong to an online application instead of an enrolment.
ALTER TABLE mpesa_stk_requests
    MODIFY COLUMN enrolment_id INT UNSIGNED NULL,
    ADD COLUMN online_application_id INT UNSIGNED NULL AFTER enrolment_id,
    ADD CONSTRAINT mpesa_stk_application_fk FOREIGN KEY (online_application_id) REFERENCES online_applications (id);

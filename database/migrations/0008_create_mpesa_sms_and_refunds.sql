-- Phase 2 (Money): M-Pesa through Daraja, SMS, refunds and the job runner.
-- New lookup tables (no ENUMs), per-school encrypted Daraja credentials, raw callbacks,
-- STK push requests, refunds, the SMS log and job run records. See docs/07-architecture.md.

-- Daraja environment of a school's credentials: sandbox or production
CREATE TABLE IF NOT EXISTS mpesa_environments (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY mpesa_environments_code_unique (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kind of M-Pesa number a school collects on: Paybill or Till (Buy Goods)
CREATE TABLE IF NOT EXISTS mpesa_shortcode_types (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY mpesa_shortcode_types_code_unique (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What a saved Daraja callback is: STK result, C2B validation or C2B confirmation
CREATE TABLE IF NOT EXISTS mpesa_callback_types (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY mpesa_callback_types_code_unique (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Progress of an STK push request: pending, paid, failed
CREATE TABLE IF NOT EXISTS mpesa_stk_statuses (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY mpesa_stk_statuses_code_unique (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- How money went back to a learner: cash, M-Pesa, bank
CREATE TABLE IF NOT EXISTS refund_methods (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY refund_methods_code_unique (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Progress of an SMS: queued, sent, delivered, failed
CREATE TABLE IF NOT EXISTS sms_statuses (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY sms_statuses_code_unique (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Why an SMS was sent: receipt, reminder, alert, one-time code, other
CREATE TABLE IF NOT EXISTS sms_types (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY sms_types_code_unique (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One set of Daraja credentials per school. Secrets are encrypted with APP_KEY
-- (App\Core\Encrypter) and never logged. callback_token_hash finds the school
-- from the token in a callback URL; the token itself is kept encrypted for display.
CREATE TABLE IF NOT EXISTS mpesa_credentials (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    mpesa_environment_id SMALLINT UNSIGNED NOT NULL,
    mpesa_shortcode_type_id SMALLINT UNSIGNED NOT NULL,
    shortcode VARCHAR(20) NOT NULL,
    till_number VARCHAR(20) NULL,
    consumer_key_enc TEXT NOT NULL,
    consumer_secret_enc TEXT NOT NULL,
    passkey_enc TEXT NULL,
    callback_token_enc TEXT NOT NULL,
    callback_token_hash CHAR(64) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    urls_registered_at DATETIME NULL,
    last_checked_at DATETIME NULL,
    last_check_ok TINYINT(1) NULL,
    updated_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY mpesa_credentials_school_unique (school_id),
    UNIQUE KEY mpesa_credentials_token_unique (callback_token_hash),
    CONSTRAINT mpesa_credentials_school_fk FOREIGN KEY (school_id) REFERENCES schools (id),
    CONSTRAINT mpesa_credentials_env_fk FOREIGN KEY (mpesa_environment_id) REFERENCES mpesa_environments (id),
    CONSTRAINT mpesa_credentials_type_fk FOREIGN KEY (mpesa_shortcode_type_id) REFERENCES mpesa_shortcode_types (id),
    CONSTRAINT mpesa_credentials_user_fk FOREIGN KEY (updated_by_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- STK push requests sent from a learner's enrolment. The STK callback finds its
-- request (and so its enrolment) by checkout_request_id.
CREATE TABLE IF NOT EXISTS mpesa_stk_requests (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NOT NULL,
    enrolment_id INT UNSIGNED NOT NULL,
    phone VARCHAR(15) NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    account_ref VARCHAR(20) NOT NULL,
    mpesa_stk_status_id SMALLINT UNSIGNED NOT NULL,
    merchant_request_id VARCHAR(64) NULL,
    checkout_request_id VARCHAR(64) NULL,
    result_code VARCHAR(10) NULL,
    result_desc VARCHAR(255) NULL,
    mpesa_callback_id INT UNSIGNED NULL,
    payment_id INT UNSIGNED NULL,
    requested_by_user_id INT UNSIGNED NULL,
    completed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY mpesa_stk_checkout_unique (checkout_request_id),
    KEY mpesa_stk_school_enrolment_idx (school_id, enrolment_id, created_at),
    CONSTRAINT mpesa_stk_school_fk FOREIGN KEY (school_id) REFERENCES schools (id),
    CONSTRAINT mpesa_stk_branch_fk FOREIGN KEY (branch_id) REFERENCES branches (id),
    CONSTRAINT mpesa_stk_enrolment_fk FOREIGN KEY (enrolment_id) REFERENCES enrolments (id),
    CONSTRAINT mpesa_stk_status_fk FOREIGN KEY (mpesa_stk_status_id) REFERENCES mpesa_stk_statuses (id),
    CONSTRAINT mpesa_stk_payment_fk FOREIGN KEY (payment_id) REFERENCES payments (id),
    CONSTRAINT mpesa_stk_user_fk FOREIGN KEY (requested_by_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every Daraja callback, saved raw before anything else happens. The matcher job
-- reads unprocessed rows; money it can't place waits with needs_review = 1.
CREATE TABLE IF NOT EXISTS mpesa_callbacks (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    mpesa_callback_type_id SMALLINT UNSIGNED NOT NULL,
    payload LONGTEXT NOT NULL,
    receipt VARCHAR(20) NULL,
    amount DECIMAL(12,2) NULL,
    account_ref VARCHAR(100) NULL,
    phone VARCHAR(100) NULL,
    payer_name VARCHAR(150) NULL,
    shortcode VARCHAR(20) NULL,
    transaction_at DATETIME NULL,
    checkout_request_id VARCHAR(64) NULL,
    ip_address VARCHAR(45) NULL,
    is_matched TINYINT(1) NOT NULL DEFAULT 0,
    needs_review TINYINT(1) NOT NULL DEFAULT 0,
    is_duplicate TINYINT(1) NOT NULL DEFAULT 0,
    payment_id INT UNSIGNED NULL,
    processed_at DATETIME NULL,
    attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    error VARCHAR(255) NULL,
    reviewed_by_user_id INT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    review_note VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    KEY mpesa_callbacks_processing_idx (is_matched, processed_at),
    KEY mpesa_callbacks_review_idx (school_id, needs_review, created_at),
    KEY mpesa_callbacks_receipt_idx (receipt),
    CONSTRAINT mpesa_callbacks_school_fk FOREIGN KEY (school_id) REFERENCES schools (id),
    CONSTRAINT mpesa_callbacks_type_fk FOREIGN KEY (mpesa_callback_type_id) REFERENCES mpesa_callback_types (id),
    CONSTRAINT mpesa_callbacks_payment_fk FOREIGN KEY (payment_id) REFERENCES payments (id),
    CONSTRAINT mpesa_callbacks_reviewer_fk FOREIGN KEY (reviewed_by_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Money given back to a learner against a payment. A payment refunded in full
-- moves to the 'refunded' status; the enrolment balance goes up by each refund.
CREATE TABLE IF NOT EXISTS payment_refunds (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NOT NULL,
    payment_id INT UNSIGNED NOT NULL,
    enrolment_id INT UNSIGNED NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    refund_method_id SMALLINT UNSIGNED NOT NULL,
    reference VARCHAR(100) NULL,
    reason VARCHAR(255) NOT NULL,
    refunded_at DATETIME NOT NULL,
    refunded_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    KEY payment_refunds_school_payment_idx (school_id, payment_id),
    KEY payment_refunds_school_enrolment_idx (school_id, enrolment_id),
    CONSTRAINT payment_refunds_school_fk FOREIGN KEY (school_id) REFERENCES schools (id),
    CONSTRAINT payment_refunds_branch_fk FOREIGN KEY (branch_id) REFERENCES branches (id),
    CONSTRAINT payment_refunds_payment_fk FOREIGN KEY (payment_id) REFERENCES payments (id),
    CONSTRAINT payment_refunds_enrolment_fk FOREIGN KEY (enrolment_id) REFERENCES enrolments (id),
    CONSTRAINT payment_refunds_method_fk FOREIGN KEY (refund_method_id) REFERENCES refund_methods (id),
    CONSTRAINT payment_refunds_user_fk FOREIGN KEY (refunded_by_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every SMS, queued first and sent by the SmsQueue job, with its cost per school.
-- dedupe_key stops a reminder for the same instalment and stage going out twice.
CREATE TABLE IF NOT EXISTS sms_log (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NULL,
    sms_type_id SMALLINT UNSIGNED NOT NULL,
    sms_status_id SMALLINT UNSIGNED NOT NULL,
    phone VARCHAR(15) NOT NULL,
    message TEXT NOT NULL,
    sender_id VARCHAR(20) NULL,
    provider VARCHAR(30) NULL,
    provider_id VARCHAR(100) NULL,
    cost DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
    segments TINYINT UNSIGNED NOT NULL DEFAULT 1,
    subject_type VARCHAR(50) NULL,
    subject_id INT UNSIGNED NULL,
    dedupe_key VARCHAR(100) NULL,
    attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    error VARCHAR(255) NULL,
    queued_by_user_id INT UNSIGNED NULL,
    sent_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY sms_log_dedupe_unique (school_id, dedupe_key),
    KEY sms_log_school_created_idx (school_id, created_at),
    KEY sms_log_status_idx (sms_status_id, created_at),
    KEY sms_log_subject_idx (school_id, subject_type, subject_id),
    CONSTRAINT sms_log_school_fk FOREIGN KEY (school_id) REFERENCES schools (id),
    CONSTRAINT sms_log_branch_fk FOREIGN KEY (branch_id) REFERENCES branches (id),
    CONSTRAINT sms_log_type_fk FOREIGN KEY (sms_type_id) REFERENCES sms_types (id),
    CONSTRAINT sms_log_status_fk FOREIGN KEY (sms_status_id) REFERENCES sms_statuses (id),
    CONSTRAINT sms_log_user_fk FOREIGN KEY (queued_by_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- When each background job last ran (bin/cron decides what is due from this).
CREATE TABLE IF NOT EXISTS job_runs (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    job VARCHAR(50) NOT NULL,
    last_started_at DATETIME NULL,
    last_finished_at DATETIME NULL,
    last_ok TINYINT(1) NULL,
    last_summary VARCHAR(255) NULL,
    last_error VARCHAR(255) NULL,
    runs INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY job_runs_job_unique (job)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

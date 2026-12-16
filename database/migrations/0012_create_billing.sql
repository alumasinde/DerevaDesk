-- Phase 5 (Self-serve): billing schools for their subscription.
-- Invoices per month of service, paid by M-Pesa to the platform's own Paybill or Till
-- (credentials in .env, never per school), raw platform callbacks, and an SMS credit ledger.
-- See docs/14-self-serve-and-billing.md.

-- Progress of an invoice: open, paid, void
CREATE TABLE IF NOT EXISTS invoice_statuses (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY invoice_statuses_code_unique (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What an invoice line charges for: subscription, SMS, SMS credit, adjustment
CREATE TABLE IF NOT EXISTS invoice_line_types (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY invoice_line_types_code_unique (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- How far a school has paid. paid_until moves to the end of each paid invoice's period;
-- suspended_by_billing marks a suspension the billing job made, which a payment lifts.
ALTER TABLE schools ADD COLUMN paid_until DATE NULL AFTER trial_ends_on;
ALTER TABLE schools ADD COLUMN suspended_at DATETIME NULL AFTER paid_until;
ALTER TABLE schools ADD COLUMN suspension_reason VARCHAR(255) NULL AFTER suspended_at;
ALTER TABLE schools ADD COLUMN suspended_by_billing TINYINT(1) NOT NULL DEFAULT 0 AFTER suspension_reason;

-- One invoice per school per period of service. invoice_no is the M-Pesa account number.
CREATE TABLE IF NOT EXISTS invoices (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    invoice_no VARCHAR(20) NULL,
    plan_id SMALLINT UNSIGNED NOT NULL,
    invoice_status_id SMALLINT UNSIGNED NOT NULL,
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    branch_count SMALLINT UNSIGNED NOT NULL,
    sms_from DATETIME NOT NULL,
    sms_to DATETIME NOT NULL,
    total DECIMAL(12,2) NOT NULL,
    amount_paid DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    issued_at DATETIME NOT NULL,
    due_on DATE NOT NULL,
    paid_at DATETIME NULL,
    voided_at DATETIME NULL,
    void_reason VARCHAR(255) NULL,
    voided_by_user_id INT UNSIGNED NULL,
    issued_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY invoices_no_unique (invoice_no),
    KEY invoices_school_period_idx (school_id, period_start),
    KEY invoices_status_due_idx (invoice_status_id, due_on),
    CONSTRAINT invoices_school_fk FOREIGN KEY (school_id) REFERENCES schools (id),
    CONSTRAINT invoices_plan_fk FOREIGN KEY (plan_id) REFERENCES plans (id),
    CONSTRAINT invoices_status_fk FOREIGN KEY (invoice_status_id) REFERENCES invoice_statuses (id),
    CONSTRAINT invoices_voided_by_fk FOREIGN KEY (voided_by_user_id) REFERENCES users (id),
    CONSTRAINT invoices_issued_by_fk FOREIGN KEY (issued_by_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS invoice_lines (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    invoice_id INT UNSIGNED NOT NULL,
    invoice_line_type_id SMALLINT UNSIGNED NOT NULL,
    description VARCHAR(255) NOT NULL,
    quantity DECIMAL(12,2) NOT NULL DEFAULT 1.00,
    unit_price DECIMAL(12,4) NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY invoice_lines_invoice_idx (invoice_id),
    CONSTRAINT invoice_lines_invoice_fk FOREIGN KEY (invoice_id) REFERENCES invoices (id),
    CONSTRAINT invoice_lines_type_fk FOREIGN KEY (invoice_line_type_id) REFERENCES invoice_line_types (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every Daraja callback to the platform's own shortcode, saved raw first.
-- The billing matcher job places the money on an invoice; what it can't place waits for review.
CREATE TABLE IF NOT EXISTS billing_callbacks (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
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
    invoice_id INT UNSIGNED NULL,
    is_matched TINYINT(1) NOT NULL DEFAULT 0,
    needs_review TINYINT(1) NOT NULL DEFAULT 0,
    is_duplicate TINYINT(1) NOT NULL DEFAULT 0,
    processed_at DATETIME NULL,
    attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    error VARCHAR(255) NULL,
    reviewed_by_user_id INT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    review_note VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY billing_callbacks_processing_idx (processed_at),
    KEY billing_callbacks_review_idx (needs_review, created_at),
    KEY billing_callbacks_receipt_idx (receipt),
    CONSTRAINT billing_callbacks_type_fk FOREIGN KEY (mpesa_callback_type_id) REFERENCES mpesa_callback_types (id),
    CONSTRAINT billing_callbacks_invoice_fk FOREIGN KEY (invoice_id) REFERENCES invoices (id),
    CONSTRAINT billing_callbacks_reviewer_fk FOREIGN KEY (reviewed_by_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Money received against an invoice: from M-Pesa (receipt unique, so it counts once) or recorded by platform staff.
CREATE TABLE IF NOT EXISTS invoice_payments (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    invoice_id INT UNSIGNED NOT NULL,
    school_id INT UNSIGNED NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    payment_method_id SMALLINT UNSIGNED NOT NULL,
    mpesa_receipt VARCHAR(20) NULL,
    reference VARCHAR(100) NULL,
    note VARCHAR(255) NULL,
    billing_callback_id INT UNSIGNED NULL,
    paid_at DATETIME NOT NULL,
    recorded_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY invoice_payments_receipt_unique (mpesa_receipt),
    KEY invoice_payments_invoice_idx (invoice_id),
    KEY invoice_payments_school_idx (school_id, paid_at),
    CONSTRAINT invoice_payments_invoice_fk FOREIGN KEY (invoice_id) REFERENCES invoices (id),
    CONSTRAINT invoice_payments_school_fk FOREIGN KEY (school_id) REFERENCES schools (id),
    CONSTRAINT invoice_payments_method_fk FOREIGN KEY (payment_method_id) REFERENCES payment_methods (id),
    CONSTRAINT invoice_payments_callback_fk FOREIGN KEY (billing_callback_id) REFERENCES billing_callbacks (id),
    CONSTRAINT invoice_payments_user_fk FOREIGN KEY (recorded_by_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- STK pushes for an invoice, sent from the school's Subscription page to the platform shortcode.
CREATE TABLE IF NOT EXISTS billing_stk_requests (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    invoice_id INT UNSIGNED NOT NULL,
    phone VARCHAR(15) NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    mpesa_stk_status_id SMALLINT UNSIGNED NOT NULL,
    merchant_request_id VARCHAR(64) NULL,
    checkout_request_id VARCHAR(64) NULL,
    result_code VARCHAR(10) NULL,
    result_desc VARCHAR(255) NULL,
    requested_by_user_id INT UNSIGNED NULL,
    completed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY billing_stk_checkout_unique (checkout_request_id),
    KEY billing_stk_school_idx (school_id, created_at),
    CONSTRAINT billing_stk_school_fk FOREIGN KEY (school_id) REFERENCES schools (id),
    CONSTRAINT billing_stk_invoice_fk FOREIGN KEY (invoice_id) REFERENCES invoices (id),
    CONSTRAINT billing_stk_status_fk FOREIGN KEY (mpesa_stk_status_id) REFERENCES mpesa_stk_statuses (id),
    CONSTRAINT billing_stk_user_fk FOREIGN KEY (requested_by_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- SMS credit per school in shillings: grants from platform staff (+) and what invoices used (-).
-- The balance is the sum; an invoice takes credit off its SMS line, never off the subscription.
CREATE TABLE IF NOT EXISTS sms_credit_entries (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    reason VARCHAR(255) NOT NULL,
    invoice_id INT UNSIGNED NULL,
    created_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    KEY sms_credit_school_idx (school_id, created_at),
    CONSTRAINT sms_credit_school_fk FOREIGN KEY (school_id) REFERENCES schools (id),
    CONSTRAINT sms_credit_invoice_fk FOREIGN KEY (invoice_id) REFERENCES invoices (id),
    CONSTRAINT sms_credit_user_fk FOREIGN KEY (created_by_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

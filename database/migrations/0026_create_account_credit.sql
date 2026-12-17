-- 0026_create_account_credit.sql
-- Money a school paid beyond an invoice's total, kept as credit in shillings and taken
-- off its next invoices (subscription and SMS alike). Separate from sms_credit_entries,
-- which only platform staff grant and which only comes off the SMS line.
-- Overpayments add (+, with the payment that brought them); invoices that use it take (-);
-- a voided invoice gives back what it used. The balance is the sum.
CREATE TABLE IF NOT EXISTS account_credit_entries (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    school_id INT UNSIGNED NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    reason VARCHAR(255) NOT NULL,
    invoice_id INT UNSIGNED NULL,
    invoice_payment_id INT UNSIGNED NULL,
    created_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    KEY account_credit_school_idx (school_id, created_at),
    CONSTRAINT account_credit_school_fk FOREIGN KEY (school_id) REFERENCES schools (id),
    CONSTRAINT account_credit_invoice_fk FOREIGN KEY (invoice_id) REFERENCES invoices (id),
    CONSTRAINT account_credit_payment_fk FOREIGN KEY (invoice_payment_id) REFERENCES invoice_payments (id),
    CONSTRAINT account_credit_user_fk FOREIGN KEY (created_by_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

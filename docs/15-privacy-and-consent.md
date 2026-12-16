# Privacy and consent

How DerevaDesk meets the Kenyan Data Protection Act, 2019 and the Consumer Protection Act, 2012 in the app itself. The texts of the terms of service and privacy policy are drafts for a lawyer to review; this page covers how the app shows them and keeps the promises they make.

Schools are the data controllers for their learners and staff; the company running DerevaDesk is their data processor (s.42), and the controller for owners' accounts and billing.

## Terms and privacy pages

`/terms` and `/privacy` are public, linked from every sign-in page and the sign-up form, and stay open during maintenance. Their text lives in `resources/views/legal/`. Company details, providers and periods come from `.env`:

| Placeholder | `.env` key |
| --- | --- |
| App and company name, support contacts, billing periods, backup days | `APP_NAME`, `APP_COMPANY_NAME`, `SUPPORT_*`, `BILLING_*`, `PLATFORM_MPESA_SHORTCODE`, `BACKUP_KEEP_DAYS` |
| Versions and effective dates | `LEGAL_TERMS_VERSION`, `LEGAL_TERMS_EFFECTIVE_DATE`, `LEGAL_PRIVACY_VERSION`, `LEGAL_PRIVACY_EFFECTIVE_DATE` |
| Company registration, address, ODPC registration, privacy email, data protection officer, VAT | `LEGAL_COMPANY_REGISTRATION_NO`, `LEGAL_COMPANY_ADDRESS`, `LEGAL_ODPC_REGISTRATION_NO`, `LEGAL_PRIVACY_EMAIL`, `LEGAL_DATA_PROTECTION_OFFICER`, `LEGAL_VAT_STATEMENT` |
| Policy periods and venue | `LEGAL_SUSPENSION_CLOSE_DAYS`, `LEGAL_BILLING_RECORD_YEARS`, `RETENTION_DAYS_AFTER_CLOSURE`, `LEGAL_DISPUTE_VENUE` |
| Providers and where they keep data | `LEGAL_HOSTING_*`, `LEGAL_BACKUP_*`, `LEGAL_SMS_PROVIDER_*`, `LEGAL_EMAIL_PROVIDER*` |

A value left empty shows on the page as a highlighted placeholder with its name, and a banner says the text is not final. Nothing is invented.

## Accepting the terms

- The sign-up form has an unticked box to accept both documents, with links that open them in a new tab. Without it the form is refused and no code is sent.
- When the school is made, `legal_acceptances` gets one row per document with the version, time, user and IP, and the owner gets an SMS with links to both documents and their versions (the copy of the terms, Consumer Protection Act ss.31 to 33).
- While a version is empty the version recorded is `draft`, and nobody is asked again.
- Once `LEGAL_TERMS_VERSION` or `LEGAL_PRIVACY_VERSION` is set, and each time it changes, a user with `subscription.accept_terms` (the owner by default) is sent to `/terms/accept` before anything else in the school app, and accepts once for the school. Other staff are not held up. Each acceptance is written to the audit log (`accept_terms`).

## Marketing consent

Marketing is opt-in (General Regulations 2021, reg. 15): the sign-up box for product news and offers is unticked, and `users.marketing_opt_in` is off by default. Each user can turn it on or off on their account page (**Account**); each change records the time and an audit entry (`marketing_change`). Receipts, reminders, codes, invoices and notices about the service are not marketing and are not affected.

## Learners under 18

The Act asks for a parent's or guardian's consent before a child's data is processed (s.33). When a learner's date of birth makes them under 18, the learner form requires the parent or guardian's first and last name, phone and relationship, and a box confirming they agreed. The app records when consent was first given and by whom (`guardian_consent_at`, `guardian_consent_by_user_id`), and keeps that date on later saves. For an adult, guardian details are cleared. When no date of birth is given, guardian details are optional.

## Erasing a learner

`learners.erase` (sensitive, owner only by default) opens **Erase details** on a learner's page, for a request under s.40 or when the school no longer needs the details. The user types the learner number and a reason. In one transaction:

- the learner's name becomes "Erased learner", and phone, email, gender, ID, date of birth, provisional licence and guardian details are removed; the learner is soft-deleted and can't be restored;
- payment notes, lesson notes, M-Pesa payer names, phones and raw callback payloads for their payments, and STK request phones are cleared;
- SMS sent about their enrolments, payments, lessons and link, and SMS to their phone (unless another learner or staff member in the school uses it), are replaced with `[erased]`;
- their link stops working, and audit entries about them keep the action but lose the before and after values;
- amounts, receipt numbers, M-Pesa receipt codes, dates and the learner number stay, so balances and reports still add up.

The erase itself is logged (`erase`) with the reason.

## Closing a school's account

`subscription.close` (sensitive, owner only by default) shows **Close account** on the Subscription page. The owner types the school's name and a reason. The account closes at once: the status becomes cancelled, nobody can log in, no more invoices are made (billing skips cancelled schools), and there is no refund for the rest of a paid month. Unpaid invoices already issued stay owed. The close is logged (`close_account`). It also works while a school is suspended or has a new terms version to accept.

Platform staff with `platform.schools.reopen_closed` can reopen a closed account from the school's page in the platform portal while its data is kept; it comes back suspended, so they reactivate it on purpose (`reopen`).

## Retention after closing

The `retention` job (daily, in `bin/cron`) erases the personal details of every school closed by its owner, or deleted by platform staff, more than `RETENTION_DAYS_AFTER_CLOSURE` days ago: every learner as above, staff names, phones, emails and passwords (the users are switched off and soft-deleted), instructor licence numbers, the school's SMS texts, M-Pesa payloads and Daraja keys, and audit details. Invoices, payments and the school's name stay, for tax records. It sets `schools.data_erased_at` and logs `retention_erase`; such a school can't be reopened.

When `RETENTION_DAYS_AFTER_CLOSURE` is empty, nothing is erased automatically.

## Encrypted backups

`bin/backup-db` encrypts every backup with AES-256 (`openssl enc -aes-256-cbc -pbkdf2`) using the key file in `BACKUP_ENCRYPTION_KEY_FILE`, and refuses to run without one unless `BACKUP_ALLOW_UNENCRYPTED=true`. `bin/decrypt-backup` restores. Setting up the key is in [Contributing and CI](09-contributing-and-ci.md#backups).

## Still to decide

These are the owner's calls, not the app's, and stay as placeholders until set: the company registration and address, ODPC registration number, privacy contact and data protection officer, VAT statement, providers and their countries, the dispute venue, how long billing records are kept, how long a suspended school waits before it may be closed, the retention period after closing, and the first versions and effective dates. A lawyer should review both texts before the first version is set.

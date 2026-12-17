# Features

## MVP

The MVP does four jobs: enrol and bill, collect fees, schedule lessons, and keep the school compliant. Anything else waits.

### 1. Courses and enrolment

- Course packages per licence class (A to G), with price, lesson count and theory hours.
- Enrol a learner with first, middle and last name, phone, ID number, class and branch.
- Track provisional licence number and expiry, and the NTSA test date.

### 2. Fees and M-Pesa

- Instalment plans: deposit plus fixed instalments, or pay as you go.
- STK push from the learner record, and Paybill or Till payments matched by account number.
- Automatic receipts by SMS; a balance on every learner.
- SMS reminders when a balance is due or overdue.
- Manual payments (cash, bank) recorded by staff, with a receipt. These ship in Phase 1, before M-Pesa.
- A review list for M-Pesa payments that could not be matched, where a clerk assigns them by hand.

### 3. Lessons and fleet

- Book lessons by instructor, car and time slot, with clash checks.
- Instructor marks a lesson done from a phone, with a short progress note.
- Cars with plate, class, insurance expiry and inspection expiry.

### 4. Compliance

- Instructor records with licence number and expiry.
- A per-branch check that shows at least two active instructors.
- Alerts 30 and 7 days before any insurance, inspection, instructor or school licence expires.

### 5. Multi-branch and reports

- Branches under one school, with per-branch staff.
- Roles the owner creates and edits, built from granular permissions, each assigned to all branches or one branch.
- Daily cash report, balances owed, lessons given per instructor.
- CSV export of learners and payments.

### Platform (needed to sell, Phase 5)

- Public sign-up with a 30-day free trial.
- Plans and billing by M-Pesa.
- Status page for the app, M-Pesa callbacks and SMS sending.

## Acceptance checks for the MVP (Proposed)

A feature is done when a pilot school can do the job end to end on a 360 px Android phone without help:

| Job | Done when |
| --- | --- |
| Enrol a learner | Learner, enrolment and payment plan exist in three taps or fewer, and the learner gets an SMS with their learner number |
| Collect a fee | An STK push or Paybill payment appears on the learner's balance within a minute of the M-Pesa callback, with an SMS receipt |
| Chase a balance | A learner with an overdue instalment gets one reminder SMS, logged and costed in `sms_log` |
| Book a lesson | A clash on instructor or car is refused with a plain message naming the clash |
| Mark a lesson done | The instructor does it from the phone schedule in one tap, with an optional note |
| Stay compliant | An insurance expiry 30 days out shows on the owner dashboard and sends an alert |

## Later features

These come after paying schools ask for them, roughly in this order.

- Online theory tests in English and Swahili, scored per learner.
- A public enrolment page per school, with M-Pesa deposit. See [Public school page](16-public-school-page.md).
- Instructor pay: lessons given times rate, with a monthly payslip.
- Fuel and car expense log, with cost per lesson.
- Lead tracking for enquiries from Facebook, WhatsApp and walk-ins.
- Certificates and course completion letters as PDF.
- An eCitizen helper that prepares learner details for NTSA forms, if NTSA allows it.
- WhatsApp reminders alongside SMS.
- Dark mode and keyboard shortcuts for office staff.

## Out of scope

- Holding learner money on behalf of schools. Each school uses its own Paybill or Till.
- A native mobile app. Every portal is a server-rendered web page that works on a cheap Android phone.
- Direct submission to NTSA or eCitizen, unless NTSA allows an automated link.

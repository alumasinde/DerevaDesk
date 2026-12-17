# Compliance and reports (phase 4)

This doc sets the rules for expiry alerts, the two-instructors-per-branch check, the owner and branch manager dashboards, the reports and CSV exports. It adds detail to [Features](03-features.md), [UX and dashboard](04-ux-and-dashboard.md) and the [Data model](06-data-model.md); where those are silent, this doc decides.

## Expiry alerts

- Four dates are watched: each car's **insurance** and **inspection** expiry, each active instructor's **NTSA instructor licence** expiry, and the **school's NTSA licence** expiry (School settings or the Compliance page).
- An alert opens when a date is 30 days away or less, or has already passed. It is one row in `alerts` per thing and date (for example "insurance of KDA 123A, 31 Jan 2027"), so the same expiry is never listed twice.
- SMS notices go out twice: once when 30 days or less are left, and once when 7 days or less are left (or the date has passed). A date first seen with 7 days or less left gets only the second notice. Each notice is sent once per person (dedupe key per alert, stage and user).
- Who gets the SMS: active staff who hold `compliance.alerts_receive` in the alert's branch. School licence alerts go to those who hold it on all branches. Sending can be switched off in School settings (`alert_sms_enabled`), and notices are only queued in the daytime hours set in `.env`, like fee reminders.
- An alert closes by itself when the date is renewed (moved more than 30 days ahead), the car or instructor is deleted, or the instructor is deactivated. Staff with `compliance.alerts_resolve` can close an expiry alert by hand with a note, for example "Renewal paid, sticker coming". A closed alert for the same thing and date doesn't open again.
- Expired insurance, inspection or instructor licence already blocks booking (phase 3). Alerts warn before that happens.

The lead days and the minimum instructors are in `.env`, so they can change without code:

```dotenv
ALERT_DAYS_AHEAD="30,7"
MIN_INSTRUCTORS_PER_BRANCH=2
EXPORT_MAX_ROWS=50000
```

## Two-instructors-per-branch check

- Each live branch should have at least `MIN_INSTRUCTORS_PER_BRANCH` (default 2) qualified instructors: active, not deleted, and with a licence that has not expired (an empty expiry counts as qualified, since it is not entered yet).
- A branch below the minimum gets an open `instructor_count` alert, shown on the dashboard and the Compliance page and sent by SMS once, like the 30-day notice. It closes by itself when the branch has enough instructors again. It can't be closed by hand.

## When the checks run

- The `expiry_alerts` job runs every hour from `bin/cron` and checks every working school.
- Saving or deleting a car or an instructor, and changing the school licence, checks that school again at once, without SMS, so the dashboard is never an hour behind.
- The Compliance page has a **Check now** button for staff with `compliance.alerts_view`.

## Owner dashboard

The layout follows [UX and dashboard](04-ux-and-dashboard.md#owner-dashboard). Each block loads on its own from `/s/{slug}/app/dashboard/{block}`, so a slow block doesn't hold up the page, and the branch filter (`?branch=`) reloads only the blocks.

| Block | Shows | Needs |
| --- | --- | --- |
| Top numbers | Collected today, collected this month (with last month's total), balances owed, learners active | `payments.view` for the money figures |
| Needs action | Overdue balances, unmatched M-Pesa payments, expiries in the next 30 days, branches below the minimum instructors, each linking to the fix | Each line needs the permission of the page it links to |
| Today | Lessons booked, done and missed by branch, and cars off the road | `lessons.view`, `vehicles.view` |
| Trends | 12-week bars of collections and new enrolments; pass rate by instructor once results are recorded | `reports.collections_trend`, `reports.pass_rates` |
| Branch table | One row per branch: collected this month, balances owed, lessons this week, open alerts. A row filters the dashboard to that branch | `dashboard.view_all_branches` |

- "Collected" is money that came in (recorded payments, including ones later refunded) less refunds paid out in the same period, so the figure matches the daily cash report.
- An overdue balance is an enrolment where the part of the fee due by today, from its payment plan, is not fully paid.
- Pass rate by instructor counts enrolments with a pass or fail result, credited to the instructor of the enrolment's last done lesson.

## Branch manager dashboard

The same blocks, limited to the branches the manager's `dashboard.view` covers. A manager of one branch sees that branch's name as the heading and no branch table. Instructors keep only the day view (`/today`).

## Reports

All reports are under `/s/{slug}/app/reports` (`/reports/cash`, `/reports/balances`, `/reports/lessons`), limited to the user's branches, with a branch filter and a **Download CSV** button (`?format=csv`) for staff with `reports.export`. A CSV covers only the branches where the user holds both the report's permission and `reports.export`. A branch filter outside the user's branches is ignored.

| Report | Permission | Shows |
| --- | --- | --- |
| Daily cash | `reports.cash_daily` | For one day: money in by method (cash, bank, M-Pesa STK, Paybill, Till) and by branch, each payment, refunds paid out, and the net. Prints on one page |
| Balances owed | `reports.balances` | Each enrolment with a balance: learner, course, branch, balance, the overdue part, and the last payment date. Filter to overdue only |
| Lessons per instructor | `reports.lessons_per_instructor` | For a date range (this month by default, up to 366 days): per instructor, lessons booked, done, missed and cancelled, and hours done |
| Lesson progress | `reports.lesson_progress` | Per enrolment: lessons planned vs done for each type that counts toward the course, extra lessons taken, mock test results, the last done lesson and the next booked one with instructor. This is the per-learner lesson record an NTSA inspection asks for |

## CSV exports

| Export | Permission | Notes |
| --- | --- | --- |
| Learners | `learners.export` and `learners.view` | The learners list with its current filters (`/learners/export`). Phone and email only with `learners.view_contact`; ID type, ID number and date of birth only with `learners.view_id_number`; balance only with `payments.view` |
| Payments | `payments.export` and `payments.view` | The payments list with its current filters (`/payments/export`) |
| Reports | `reports.export` and the report's permission | Each report's rows as shown. The daily cash file lists payments and refunds (refunds as negative amounts) and ends with a Net row |

- Files are UTF-8 with a byte-order mark so Excel opens them correctly, dates in the school's time zone (`APP_TIMEZONE`), money as plain numbers with two decimals, and phone numbers written as `0712 345 678` so Excel keeps them as text. The file name is the school's slug, what was exported and the date, for example `demo-driving-school-payments-2026-12-16.csv`.
- Each file holds at most `EXPORT_MAX_ROWS` rows (default 50,000). The audit row notes when a file hit the cap.
- An export covers only the branches where the user holds both the list's view permission and its export permission.
- A cell that starts with `=`, `+`, `-`, `@`, a tab or a carriage return is prefixed with `'` so a spreadsheet doesn't run it as a formula.
- Every export writes an `export` row to the audit log with what was exported (`learners`, `payments`, `report_cash`, `report_balances`, `report_balances_overdue`, `report_lessons`, `report_lesson_progress`), how many rows, and whether contact or ID columns were included.

## Plan limits

- A school can't add or restore a car beyond its plan's `max_vehicles` (Starter 2, Standard 5, Multi-branch no limit). The message names the plan and the limit. Cars that are off the road still count; deleted cars don't.
- A school can't add or restore a branch beyond `max_branches` (Starter 1, others no limit).
- Plan flags switch features off by removing their permissions from every user of the school, whatever their role holds: no `has_compliance` drops `compliance.*` (and the hourly alerts job skips the school), no `has_reports` drops `reports.*` (and so the dashboard trends), no `has_owner_dashboard` drops `dashboard.view_all_branches` and the branch table on the dashboard. Starter has none of the three, Standard has compliance and reports, Multi-branch has all three.
- A page the plan leaves out answers 403 with a message that names the plan and the feature. Menus hide it like any other missing permission.
- The flags are read on every request, so a plan change takes effect on the next page load. Roles keep the permissions, so moving up a plan brings the features back without editing roles. An owner can still hand on a role whose plan-gated permissions they can't use themselves.

## Settings and `.env` added

| Key | Where | Default | Meaning |
| --- | --- | --- | --- |
| `alert_sms_enabled` | School settings | 1 | Send compliance alert SMS to staff |
| `ALERT_DAYS_AHEAD` | `.env` | `30,7` | Days before an expiry when notices go out; the first opens the alert |
| `MIN_INSTRUCTORS_PER_BRANCH` | `.env` | 2 | Qualified instructors each branch needs |
| `EXPORT_MAX_ROWS` | `.env` | 50000 | Most rows in one CSV file |

## Permissions added

| Code | Name | Templates |
| --- | --- | --- |
| `compliance.alerts_receive` | Get compliance alerts by SMS | Owner, Branch manager |
| `reports.lesson_progress` | Lesson progress report (planned vs done per lesson type) | Owner, Branch manager |

The Owner role gets it in every school when the seeds run. A school's own Branch manager role made before phase 4 doesn't change by itself; the owner ticks the permission in the role editor.

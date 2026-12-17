# Self-serve and billing (phase 5)

This doc sets the rules for plans, free trials, subscription invoices, paying them by M-Pesa, suspension when unpaid, the platform admin portal, public sign-up and the status page. It adds detail to [Product overview](01-product-overview.md#pricing-and-plans), [Users, roles and portals](02-users-roles-portals.md) and the [Data model](06-data-model.md); where those are silent, this doc decides.

## Plans

- Three plans, priced per branch per month (`plans`): **Starter** (one branch, up to 2 cars, no compliance alerts or reports), **Standard** (up to 5 cars, compliance alerts and reports) and **Multi-branch** (any number of branches and cars, with the owner dashboard). Prices are estimates to test with owners; platform staff edit them in the platform portal.
- What a plan leaves out is enforced for every role, the owner included, as [Compliance and reports](13-compliance-and-reports.md#plan-limits) says.
- The owner changes plan on **Subscription** (`subscription.change_plan`). Platform staff can change it for a school (`platform.schools.change_plan`). A school can't move to a plan its branches or cars don't fit; the page says what to close or retire first. Features and limits change at once; the price applies from the next invoice. Every change is in the audit log.

## Free trial

- A new school starts on a free trial of `BILLING_TRIAL_DAYS` (30) days, counted from the day it signs up in Nairobi time. Its status is **trial**.
- The trial needs no M-Pesa details up front. The dashboard shows "Free trial until …" to anyone who can see Subscription.
- Platform staff can extend a trial (`platform.trials.extend`). Extending also voids any open invoice with nothing paid whose period starts on or before the new trial end, since those days are now free; the next invoice starts the day after the trial. A school suspended for an unpaid bill is reactivated at once, and it isn't suspended again for the voided invoice.

## Invoices

- Each invoice covers one month of service, starting the day after the school is covered to: the end of the trial, then the end of each paid period. A month runs to the day before the same date next month (31 Jan runs to 27 Feb).
- The `billing` job (hourly, `bin/cron`) issues the next invoice `BILLING_INVOICE_DAYS_AHEAD` (7) days before the cover ends. One invoice per school per period, so running the job again changes nothing.
- An invoice charges:
  - the plan price for every live branch (at least one);
  - SMS sent since the last invoice at the provider's cost plus `BILLING_SMS_MARGIN_PERCENT` (20%), leaving out billing messages from the platform itself;
  - less any **SMS credit** the school has, taken off the SMS line only;
  - less any **credit from an overpayment**, taken off the whole invoice (see [Overpayments](#overpayments)).
- The invoice number (`INV000123`, prefix `BILLING_INVOICE_PREFIX`) is also the M-Pesa account number. An invoice that comes to nothing is marked paid at once.
- The invoice is due on the first day of its period (or the day it is issued, if later). The school gets an SMS when it is issued and once more on the due day, sent to the school phone (the owner's phone when the school has none).

## Paying

Schools pay to the platform's own M-Pesa shortcode, set in `.env` (`PLATFORM_MPESA_*`) and kept apart from every school's own Daraja keys.

- **From the app:** the owner opens the invoice on Subscription and presses **Send M-Pesa prompt** (`subscription.pay`). The prompt asks for the balance in whole shillings. The page shows the request until M-Pesa answers.
- **Paybill:** pay to the Paybill number with the invoice number as the account. The school's address (its slug) also works as the account and pays its oldest open invoice.
- **Till:** with `PLATFORM_MPESA_SHORTCODE_TYPE=till`, a Till payment can't carry an account, so platform staff place it from the review list.
- Callbacks for the platform shortcode go to `/hooks/platform/{PLATFORM_MPESA_CALLBACK_TOKEN}/…`, are saved raw (`billing_callbacks`), and the `billing_matcher` job places them every minute. A receipt counts once. What can't be placed waits on the platform's payments review list, where staff with `platform.payments.match` place it on an invoice or set it aside with a note.
- Platform staff can record money that came another way (cash, bank, M-Pesa by hand) with `platform.invoices.record_payment`, and void an open invoice nothing was paid on with `platform.invoices.void` (any SMS credit or overpayment credit it used goes back).
- A full payment marks the invoice paid, moves the school's `paid_until` to the end of the period and turns a trial school active.

### Overpayments

- Money paid beyond what an invoice still owes is the school's credit (`account_credit_entries`), recorded with the payment that brought it. The invoice keeps the full amount received.
- The credit first settles the school's other open invoices, oldest first, then comes off each new invoice as it is issued, on a **Credit from an earlier overpayment** line. An invoice the credit covers in full is marked paid at once and moves the cover on.
- Voiding an invoice gives back the credit it used. The owner sees the balance as **Paid ahead** on Subscription, and platform staff see it and its history on the school's page.
- An STK prompt asks for the exact balance, so only Paybill, Till and payments staff record can overpay. A payment for an invoice that is already paid goes to the school's oldest open invoice; with none open it waits on the review list.

## Suspension when unpaid

- An invoice still open `BILLING_GRACE_DAYS` (7) days after its due date suspends the school on the next run of the `billing` job, with an SMS to the school.
- A suspended school keeps only **Subscription** and its invoices, so the owner can pay. Staff who can see Subscription are sent there; everyone else gets a page that says the school is suspended and the owner can restore it. The learner link is closed while the school is suspended. Daraja callbacks for the school's own fees are still saved and matched, so money a learner pays by Paybill is never lost.
- Paying the overdue invoice reopens the school within a minute (the matcher job) when the billing job suspended it. A school suspended by platform staff stays suspended until they reactivate it.
- Billing SMS still go out while a school is suspended; other SMS for it wait.

## Public sign-up

`/signup` opens a school on a free trial without anyone from the team. Turn it off with `SIGNUP_ENABLED=false`.

1. The owner gives the school's name and town, their first, middle and last name, mobile number, email (optional), a password and a plan (`SIGNUP_DEFAULT_PLAN` is picked first). A phone or email that already has an account is refused, and nothing is made yet. They must tick an unticked box to accept the terms of service (`/terms`) and privacy policy (`/privacy`); a second, optional box asks for product news and offers, also unticked.
2. A 6-digit code goes to that phone by SMS. It works for 10 minutes and allows 5 tries. A new code can be asked for once a minute, up to 3 per sign-up; a phone gets at most 6 codes a day and an address 20. Codes are kept only as hashes.
3. The right code makes the school (with its address from its name, plus a number when taken), its main branch, the role templates and the owner, starts the trial, records the terms and privacy versions the owner accepted in `legal_acceptances`, writes `signup` to the school's audit log and signs the owner in. An SMS with links to both documents and their versions follows, as the copy of the terms the Consumer Protection Act asks for (best effort).
4. Unconfirmed sign-ups are cleared after 48 hours by the `billing` job; a confirmed one keeps no password or code.

Sign-up codes go straight to the SMS provider, not through a school's SMS log, so they are never billed to a school.

How the terms, consent and closing an account work is in [Privacy and consent](15-privacy-and-consent.md).

## Set-up checklist

A school made by sign-up (or `bin/create-school`) opens on `/s/{slug}/app/setup`, and the dashboard points there until the owner finishes or hides it. Each step is done when the school has the thing it asks for:

1. Pick the licence classes taught, each with its price and number of lessons; each becomes a course.
2. Add cars. 3. Add instructors. 4. Add the Paybill or Till (can be skipped: cash and payments recorded by hand work without it). 5. Enrol a first learner.

The checklist needs `settings.setup` (owners; not branch managers). **Settings** opens it again after it is hidden.

## Platform portal

Platform staff (users with no school) sign in on the same page and land on `/platform`. What each person sees follows their platform role; the three templates are in [Roles and permissions](11-roles-and-permissions.md).

- **Overview:** schools by status, trials ending this week, overdue invoices, subscription payments waiting to be matched and the health of the app, M-Pesa callbacks and SMS.
- **Schools:** search by name, phone or status. A school's page shows its plan, trial, paid-until date, SMS credit, recent invoices and support notes. From there staff edit the name and contacts, extend a trial (with a reason), change the plan, suspend or reactivate (with a reason), issue an invoice now, add or take away SMS credit, and keep support notes.
- **Support view:** `platform.schools.impersonate` opens the school's own pages read-only, with a yellow bar that says so and ends the view. It sees only pages that need a view permission, never exports, money changes or settings forms, and every form is refused. The start and end are written to both the platform and the school audit log.
- **Plans:** edit prices, limits and features. **Invoices:** filter by status, record a payment taken by hand (cash, bank, Paybill or Till with a reference) or void an invoice with a reason. **Payments:** subscription payments that came in without a matching invoice, to match to an invoice or dismiss with a note.
- **Adding a school:** `platform.schools.create` opens a school on the normal free trial with its plan, first branch and owner, the same as public sign-up but with no SMS code. Staff type a temporary password for the owner, who must choose their own at first sign-in.
- **Deleting a school:** `platform.schools.delete` shows what the school holds and any open invoices, then asks for the school's name typed out and a reason. Deleting is soft: nobody at the school can sign in, its address stops working, its jobs, reminders and SMS stop and it leaves the lists, but no data is erased, open invoices stay as they are and the address stays reserved. Who deleted it, when and why are kept on the school and written to both audit logs. `platform.schools.restore` brings it back from the Deleted filter on the Schools list, suspended, so staff reopen it on purpose.
- **Platform staff and roles:** add platform staff with a role and a temporary password, edit their names and contacts, switch accounts off or on, set a new temporary password, give or take away roles, and make, edit or delete platform roles with their own permissions. The rules are in [Roles and permissions](11-roles-and-permissions.md#platform-admin-portal).
- **Lookup lists:** see every lookup list. Values of every list can be renamed and reordered. Open lists (licence classes, genders, ID documents, refund methods) also take new values and can switch values off, so they leave the drop-downs while old records keep them; at least one value stays on. Fixed lists, whose codes the app relies on, take no new values and can't be switched off.
- **Health:** each background job's last run and whether it is late, stuck SMS and M-Pesa callbacks, and the maintenance switch. **Audit log:** everything platform staff did.

Every change on these pages needs its own permission and is written to the audit log.

## Status page

`/status` (and `/status.json` for monitors) is open to anyone, with no sign-in, and stays open during maintenance. It shows three parts, each working, slow or partly working, or not working:

| Part | Working when |
| --- | --- |
| App | The database answers and every background job ran on time and without error on its last run |
| M-Pesa payments | No school or subscription callback has waited more than 15 minutes to be placed |
| SMS sending | No SMS has waited more than 15 minutes in the queue, and fewer than one in five failed in the last day |

- The `status` job takes a reading of each part every 5 minutes. Each part shows a bar per day for 30 days (its worst reading that day) and its uptime: the share of readings that were not "not working". Readings are kept 90 days.
- Platform staff with `platform.status_page.manage` post incidents from **Status page** in the portal: a title, what people should know, the part (or the whole service), how bad and where it stands (investigating, cause found, fixed and watching, resolved). An open incident makes its part show at least that bad. Resolved incidents stay on the page for 14 days. Every change is in the platform audit log.
- The page uses `APP_NAME`, the brand icon and the support phone and email from `.env`. Point `APP_STATUS_URL` at it.

## Settings in `.env`

```dotenv
SIGNUP_ENABLED=true
SIGNUP_DEFAULT_PLAN=standard

BILLING_TRIAL_DAYS=30
BILLING_INVOICE_DAYS_AHEAD=7
BILLING_GRACE_DAYS=7
BILLING_SMS_MARGIN_PERCENT=20
BILLING_INVOICE_PREFIX=INV

PLATFORM_MPESA_ENVIRONMENT=sandbox
PLATFORM_MPESA_SHORTCODE_TYPE=paybill
PLATFORM_MPESA_SHORTCODE=
PLATFORM_MPESA_TILL_NUMBER=
PLATFORM_MPESA_CONSUMER_KEY=
PLATFORM_MPESA_CONSUMER_SECRET=
PLATFORM_MPESA_PASSKEY=
PLATFORM_MPESA_CALLBACK_TOKEN=
```

Paying by prompt stays off until the shortcode, keys and a callback token of at least 32 characters are set. Without them, invoices still go out and platform staff record payments by hand.

# Public school page (later phase)

This doc describes the public site each school gets: how one design carries every school's name and brand, what it shows, and how an online application with an M-Pesa deposit turns into an admission. It adds detail to the [Public school page](02-users-roles-portals.md) portal and the [later features](03-features.md#later-features) list. **Built** (migrations 0021 to 0025), except where marked Proposed.

## One site design, many schools

- Every school gets the same site, filled in from its own records. No school has its own code or template.
- **Pages:** `/s/{slug}` is the landing page, with `/about`, `/courses`, `/apply`, `/contact` and `/check` under it. A shared sticky menu, a dark footer and per-page hero bands carry the design; public pages are indexable (`robots` opens up there only).
- **Template and sections:** under Settings → Public page (`public_page.manage`) the school picks a template (`classic` light or `bold` full-colour hero), writes its own headline and about text, and switches optional sections on and off (numbers strip, about, branches on home, requirements, pass rate, fleet). Turning off About removes the menu link and the page too.
- **Address:** `/s/{slug}` (for example `/s/rapid-drivers`), as the rest of the docs assume. A subdomain (`{slug}.{APP_DOMAIN}`) or a school's own domain can be added later without changing the site. Path or subdomain is still open in [Risks and open questions](10-risks-and-open-questions.md).
- **Brand:** the school sets a logo and one primary colour under Settings → Public page (`public_page.manage`), either typed as a hex code or picked from a fixed palette of eight colours. The page uses that colour for buttons, links and headings. When the save happens, the app checks the colour against white at 4.5:1 (white text on it, or it as text on white); too light a colour is refused and the page keeps `brand-600`. No other colour is set by schools, so red and green keep their meaning.
- **Photos:** the school uploads up to 8 photos (JPG, PNG or WebP, 8 MB each) under Settings → Public page. They are resized to 1600px, re-encoded as JPEG and stored under `storage/uploads/public/{school}/`, never in the webroot, and served through `/s/{slug}/media/{file}` only while the page is published. On the site they form a carousel inside a framed, rounded card: the hero's right column on Home, beside the headline, and a wide photo band on About. With no photos, Home shows a popular-courses card there instead.
- **Look and layout:** see [Look and layout](#look-and-layout) below.
- **Platform credit:** "Runs on {{ app.name }}" in the footer, linking to the public sign-up page. Every school page advertises DerevaDesk.
- **Content source:** courses, prices, instalment options and branches come from the same tables the office uses (`courses`, `branches`, payment plan rules). A price change in the office shows on the page at once. Only rows the school marks as shown online appear.
- **Off switch:** the owner can hide the page. A suspended or closed school's page shows a plain "not taking online applications" message, never its data.
- **Platform switch:** platform staff can switch a school's public page on or off from the school page in the portal (`platform.schools.public_page`, `platform_enabled`). Off beats the school's own publish flag: every public address shows the unavailable notice until the platform switches it back on. The school's settings page warns when the platform holds the page off, and each flip is audited (`public_page`).

## Look and layout

The site is built from shared Twig partials in `resources/views/public/` and the `.ps-*` classes in `resources/css/app.css`. Everything takes the school colour from one CSS variable (`--sc`); lighter and darker shades are mixed from it, so any colour that passes the white-text check works.

- **Bands:** each page is a stack of full-width bands that alternate white and a soft tint of the school colour (`ps-band-white`, `ps-band-soft`), so sections read apart without lines. The closing call to action is a dark band (`ps-band-dark`).
- **Home, in order:** hero (headline, short line, main button, "See courses and prices", three reassurance points, carousel on the right), numbers strip as a card overlapping the hero's bottom edge, courses, "How joining works" (three steps), about, branches, what to bring, closing call to action.
- **Carousel:** always inside a rounded card with a fixed shape (4:3, wider on large screens), never edge to edge, so it can't push the layout around. White round arrows, dots you can press, captions under each photo, swipe on phones, arrow keys, and autoplay every 6 seconds that pauses on hover, on focus, in a hidden tab and when the visitor asks for reduced motion. One photo shows no arrows or dots.
- **Buttons:** one partial (`_button.twig`) with four styles: primary (filled school colour, the one main action on a screen), secondary (white with a border), and light and outline-light for dark bands. Sizes small, medium and large (medium and large are at least 44px tall, small 40px); all have a visible focus ring.
- **Calls to action follow the plan:** when the school can take online applications, the main button is **Apply now** and the menu shows **Check status**. When it can't (Starter plan, or the school switched applications off), every apply button becomes **Ask about joining** or **Ask about this course**, leading to the enquiry form, and Check status is hidden, so no button leads to a form that isn't there.
- **Phones:** a bar fixed to the bottom with **Call** and the main action, on every page except apply, contact and check, which have their own form button.
- **Empty states:** no courses shown online gives a "Courses coming soon" card with a way to ask; no photos gives the courses card in the hero.
- **Inner pages** (about, courses, apply, contact, check) open with a full-colour title band with a breadcrumb back to Home.

## What the page shows

| Section | Shown | Source |
| --- | --- | --- |
| Header | School name, logo, NTSA licence number | `schools` |
| Courses | Licence class (A to G), course name, price, deposit, instalment options | `courses`, payment plan rules |
| Branches | Name, area, hours, phone, map link, WhatsApp button | `branches` |
| Requirements | Documents to bring (ID or birth certificate, photos, medical form where needed) | School setting, free text with a default |
| Trust (opt-in) | Pass rate over the last 12 months, number of cars, photos of the fleet | Test results, `vehicles` |
| Enquiry form | Name, phone, course of interest, message; no payment | Creates a lead |
| Apply and pay | The application form with M-Pesa deposit | See below |
| Check my application | Phone plus one-time SMS code shows the application's status | `online_applications` |

Pass rate shows only when the school switches it on and has at least 20 recorded results, so a small sample can't mislead.

## From application to admission

1. **Apply:** the visitor picks a course and branch and gives first, middle and last name, phone, ID document type and number, and date of birth. Under-18s also give a guardian, under the rules in [Privacy and consent](15-privacy-and-consent.md). They accept the school's terms and the privacy notice.
2. **Application, not learner:** this creates a row in `online_applications` with status **awaiting_deposit**. Nothing is written to `learners` or `enrolments` yet, so spam and abandoned forms never touch real records.
3. **Deposit:** the page sends an STK push for the course deposit to the school's own Daraja shortcode (`mpesa_credentials`), never the platform's. The callback is saved and matched like any STK payment; the account reference is the application number (`APP000123`).
4. **Paid:** a confirmed deposit moves the application to **paid**, sends the applicant an SMS with the application number, and puts it on the branch dashboard under **Needs action: new applications**. A deposit paid at the office (cash, bank, a till the app does not see) gets there the same way: a clerk with `applications.admit` presses **Deposit received** on the application.
5. **Admit:** a clerk with `applications.admit` opens it, checks the ID and details, and presses **Admit**. That creates the learner, the enrolment and the payment plan in one transaction, records the deposit as the first payment on that enrolment, and sends the learner number by SMS, exactly as an office enrolment does. An application on a course with no deposit can be admitted straight from **awaiting_deposit**.
6. **Reject or refund:** a clerk with `applications.reject` can turn an application down with a reason. A paid deposit then goes to the refund list (`payments.refund`) rather than vanishing.
7. **Expiry:** an application with no deposit after `PUBLIC_APPLICATION_EXPIRY_DAYS` (3) days is marked **expired** by the hourly job.
8. **Duplicates:** an application whose phone or ID number matches an existing learner is flagged on the review screen, so the clerk can attach it to that learner instead of creating a second one.

If the school's plan has no `has_apply_pay`, or the school unticks **Accept applications online** in page settings (`accepts_applications`), the apply page shows a plain notice pointing at the enquiry form, and a posted application is refused. With the flag but no Daraja credentials, visitors still apply online; the SMS tells them the school calls to arrange the deposit, and the dashboard lists the application under **Needs action** until a clerk records the deposit or it expires.

## Enquiries

- The enquiry form creates a lead (`online_enquiries`) with no payment. Leads show on the branch dashboard and can be marked called, enrolled or closed.
- Rate limits and a honeypot field guard both forms, answered with 429 as [Architecture](07-architecture.md) says. One-time codes for **Check my application** use the same limits as the learner link.

## Data model additions

Following the rules in the [Data model](06-data-model.md): `school_id` on every tenant row, soft deletes, lookups instead of ENUMs.

| Table | Fields |
| --- | --- |
| `online_applications` | `school_id`, `branch_id`, `course_id`, `application_number`, `first_name`, `middle_name`, `last_name`, `phone`, `id_document_type_id`, `id_number`, `date_of_birth`, guardian fields, `online_application_status_id`, `deposit_amount`, `paid_at`, `paid_amount`, `paid_mpesa_receipt`, `mpesa_stk_request_id`, `check_code_*`, `learner_id` (set on admit), `enrolment_id` (set on admit), `decided_by_user_id`, `decided_at`, `reject_reason`, `expires_at` |
| `online_enquiries` | `school_id`, `branch_id`, `course_id` (optional), `first_name`, `last_name`, `phone`, `message`, `online_enquiry_status_id`, `handled_by_user_id`, `handled_at` |
| `school_public_pages` | `school_id`, `is_published`, `platform_enabled`, `primary_colour`, `tagline`, `logo_path`, `requirements_text`, `about_text`, `template`, `show_about`, `show_stats`, `show_branches`, `show_requirements`, `show_pass_rate`, `show_fleet`, `whatsapp_phone` |
| `school_public_photos` | `school_id`, `file_name`, `caption`, `sort_order` |
| `courses`, `branches` | add `show_online` TINYINT(1) |

| Lookup table | Seeded values |
| --- | --- |
| `online_application_statuses` | awaiting_deposit, paid, admitted, rejected, expired |
| `online_enquiry_statuses` | new, called, enrolled, closed |

Admitting, rejecting and every status change write to `audit_log`.

## Permissions

New module **Applications** in the [permission catalogue](11-roles-and-permissions.md): `applications.view`, `applications.admit`, `applications.reject`, `enquiries.view`, `enquiries.update`, `public_page.manage`. Branch managers and clerks get the first five by default; owners get all six.

## Plans: core feature or add-on

Recommended split, set through the feature flags on `plans`:

| Feature | Starter | Standard | Multi-branch |
| --- | --- | --- | --- |
| Public page with courses, branches, requirements, enquiry form | Yes | Yes | Yes |
| Apply and pay (online application and M-Pesa deposit) | Add-on (off by default) | Yes | Yes |
| Pass rate and fleet sections | No | Yes | Yes |
| Custom domain | No | Add-on | Add-on |

Starter's flags are off on a fresh install and on upgraded installs whose platform staff never edited the Starter plan (migration 0025 fixes an earlier seed that switched them on). Platform staff can switch either flag on for any plan under Platform → Plans.

Why not a separate plug-in product: a page that lives outside the app would have to copy courses, prices and learners and keep them in sync. Keeping it inside the app, behind plan flags, means one source of truth and no sync bugs. It can still be sold and priced as a module.

## Open questions

- Path or subdomain for school addresses (shared with doc 10).
- Whether a school may take the full fee online, or only the deposit.
- Whether **Admit** should be automatic when the deposit is paid and nothing is flagged, with the clerk only reviewing exceptions.
- Price of the deposit add-on for Starter.

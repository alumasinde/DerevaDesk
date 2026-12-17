# DerevaDesk docs

These docs turn the DerevaDesk product spec (16 December 2026) into the reference for building the app. Read them in order the first time; later, jump to the one you need.

1. [Product overview](01-product-overview.md): what DerevaDesk is, who pays for it, and why now.
2. [Users, roles and portals](02-users-roles-portals.md): who uses which part of the app.
3. [Features](03-features.md): what is in the MVP and what waits.
4. [UX and dashboard](04-ux-and-dashboard.md): how screens should behave, and the owner dashboard.
5. [UI components](05-ui-components.md): the Twig component library, HTMX patterns, and the brand colours and fonts.
6. [Data model](06-data-model.md): tables, fields and database portability.
7. [Architecture and conventions](07-architecture.md): how the code is laid out and why.
8. [Build plan](08-build-plan.md): the order of work, phase by phase.
9. [Contributing and CI](09-contributing-and-ci.md): Docker setup, coding rules, CI and releases.
10. [Risks and open questions](10-risks-and-open-questions.md): what could go wrong and what is still undecided.
11. [Roles and permissions](11-roles-and-permissions.md): dynamic roles and the permission catalogue.
12. [Lessons and fleet](12-lessons-and-fleet.md): cars, instructors, booking with clash checks, the diary, the instructor view and the learner link.
13. [Compliance and reports](13-compliance-and-reports.md): expiry alerts, instructors per branch, the owner and branch manager dashboards, reports, CSV exports and the plan's car limit.
14. [Self-serve and billing](14-self-serve-and-billing.md): plans, free trials, subscription invoices, paying by M-Pesa, suspension when unpaid, the platform portal, public sign-up and the status page.
15. [Privacy and consent](15-privacy-and-consent.md): the terms and privacy pages, consent on sign-up, marketing consent, guardian consent for learners under 18, erasing a learner, closing a school's account, the retention job and encrypted backups.
16. [Public school page](16-public-school-page.md): one branded page per school, online applications with an M-Pesa deposit, how they become admissions, and whether it's core or an add-on.

## How to keep these docs true

- A doc describes what the code does or is about to do. When the code and a doc disagree, fix one of them in the same commit.
- Items marked **Proposed** are suggestions made while writing these docs, not decisions from the spec. Confirm or change them before building on them.
- Figures about the market and NTSA rules come from news reports dated late 2026. Check them again before using them in a pitch.

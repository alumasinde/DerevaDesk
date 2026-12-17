# Users, roles and portals

## School roles

Five roles cover a school. Roles are dynamic: they live in the database (`roles`, `permissions`, `role_permissions`, `user_roles`), each school can edit them or add its own, and the code checks granular permissions, never role names. The full design and permission catalogue are in [Roles and permissions](11-roles-and-permissions.md).

| Role | Uses it to | Main screen |
| --- | --- | --- |
| Owner | See money, branches and compliance at a glance | Dashboard across branches |
| Branch manager | Enrol learners, record payments, assign instructors and cars | Branch day view |
| Instructor | See today's lessons, mark them done, note progress | Phone schedule |
| Accounts clerk | Match M-Pesa payments, issue receipts, chase balances | Payments list |
| Learner | Check balance, lessons left, next lesson and test date | SMS and a simple link, no login |

Learners get SMS and a tracking link rather than an account, because most will not install an app for a six-week course.

The five roles below are the starting templates every school gets. Platform staff (the DerevaDesk team) are a separate group of users with no `school_id` and platform roles. They use the platform admin portal only.

### Scope of each role

- **Owner:** every branch of their school. Can manage staff, roles, settings, plans and Daraja credentials.
- **Branch manager and accounts clerk:** one branch (the role assignment's `branch_id`). Everything they list or change is limited to that branch in the repository layer, not only in the UI.
- **Instructor:** their own lessons and the learners on them.
- **Learner:** their own enrolments, reached through a signed link and a one-time code sent by SMS.

### Permissions

Permissions use `module.action`, for example `learners.view`, `learners.create`, `payments.record`, `payments.refund`, `lessons.book`, `settings.manage`. There are about 130 of them across every portal; see the [permission catalogue](11-roles-and-permissions.md#permission-catalogue-proposed).

## Portals

The system has seven portals. Each has its own layout and menu, and all of them share one login and permission system.

| Portal | Who uses it | What it covers |
| --- | --- | --- |
| Platform admin | DerevaDesk team | Schools, plans and billing, trials, SMS credit, support, system health |
| School owner | Owners | All branches: revenue, balances owed, compliance alerts, staff, settings |
| Branch office | Managers and clerks | Enrolment, payments, M-Pesa matching, lesson booking, cars, reports |
| Instructor | Instructors, on a phone | Today's lessons, mark lessons done, progress notes, learner contacts |
| Learner | Learners, by SMS link with a one-time code | Balance, pay by STK push, lessons left, next lesson and test date |
| [Public school page](16-public-school-page.md) | Anyone | A school's courses and prices, online enrolment with an M-Pesa deposit (later phase) |
| Status page | Anyone | Uptime of the app, M-Pesa callbacks and SMS sending |

### URL layout

Schools are reached by a path, for example `app.example.co.ke/s/{slug}`. Phase 1 builds one staff app per school; what each person sees in it comes from their permissions, not from a separate portal per role.

| Portal | Path | Built in |
| --- | --- | --- |
| Login (school staff, by email or phone) | `/login` | Phase 1 |
| Platform staff login | `ADMIN_URL` (default `/platform/login`) | Phase 5 |
| Sign-up for a new school, confirmed by SMS code | `/signup` | Phase 5 |
| School staff app (owner, branch office, clerks) | `/s/{slug}/app/...` | Phase 1 |
| Instructor phone view | `/s/{slug}/app/today` | Phase 3 |
| Learner | `/s/{slug}/l/{token}` | Phase 3 |
| Public school page | `/s/{slug}` | Later |
| Platform admin | `/platform/...` | Phase 5 |
| Status page | `/status` | Phase 5 |

The platform login lives on its own address (`ADMIN_URL`) so the staff portal is not entered through the school login page; it only accepts accounts with no `school_id`, sends guests of `/platform/...` there, and anything else is a 404 or a bounce to the main login.

A school slug that doesn't belong to the signed-in user returns 404, so slugs can't be probed.

After login, a user lands on their school's dashboard, and the menu shows only what their permissions allow. A user with more than one role sees the union of what those roles allow.

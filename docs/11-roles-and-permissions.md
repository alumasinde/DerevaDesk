# Roles and permissions

DerevaDesk uses dynamic, database-driven RBAC. **Permissions** are fixed by the system: each one guards a specific action in the code. **Roles** are dynamic: each school creates, renames and edits its own roles and picks which permissions each one holds. Nothing about roles is hard-coded.

## How it works

- A permission is a code in the form `module.action`, for example `payments.record`. The code checks permissions, never role names.
- A school starts with copies of the default role templates (below). The owner can edit them, delete them, or add new roles such as "Front desk" or "Senior instructor".
- A user can hold several roles. Their permissions are the union of those roles.
- Each role assignment has a scope: all branches, or one branch. A clerk at Thika gets the Accounts clerk role scoped to Thika; an area manager gets Branch manager scoped to all branches.
- Some permissions have an `_own` variant (for example `lessons.view_own`) that limits the action to records linked to the user, such as an instructor's own lessons.
- Learners do not log in and have no roles. The learner portal is reached by a signed SMS link with a one-time code, and shows only that learner's records.

## Safety rules

- Every school keeps at least one active user holding `roles.assign` and `settings.manage` on all branches. The app refuses a change that would remove the last one (editing or deleting a role, removing an assignment, deactivating or deleting a user) and rolls the whole change back.
- A user cannot grant or take away a permission they do not hold themselves, cannot edit their own roles, and cannot edit or delete a role they hold. Assigning a role for one branch needs `roles.assign` in that branch; an all-branches assignment needs it on all branches.
- The template marked as the owner role is `is_locked`: it cannot be deleted and always holds every school permission.
- Every role, permission and assignment change is written to `audit_log`.
- Permission checks run on the server, in route middleware and again in services for data scope. The UI hides buttons a user cannot use, but hiding is never the protection.
- A user's effective permissions are cached for the session and cleared when any of their roles or assignments change.

## Tables

| Table | Columns (Proposed) |
| --- | --- |
| permission_modules | lookup shape (see [Data model](06-data-model.md#lookup-tables)), plus `is_platform` TINYINT(1) |
| permissions | `id`, `permission_module_id`, `code` (unique, `module.action`), `name`, `description`, `is_sensitive` TINYINT(1), `is_platform` TINYINT(1), `sort_order` |
| roles | `id`, `school_id` (NULL for platform roles and templates), `name`, `description`, `is_template` TINYINT(1), `is_locked` TINYINT(1), `is_platform` TINYINT(1) |
| role_permissions | `role_id`, `permission_id` |
| user_roles | `id`, `user_id`, `role_id`, `branch_id` NULL (NULL means all branches), `granted_by_user_id`, `granted_at` |

Permissions marked `is_sensitive` (personal ID numbers, refunds, reversals, exports, role changes) are shown with a warning on the role editor, so owners think before granting them.

## Default role templates (Proposed)

Copied into each school at sign-up. Schools change them freely after that, except the locked owner role.

| Template | Scope | Holds |
| --- | --- | --- |
| Owner (locked) | All branches | Every school permission |
| Branch manager | One branch | Everything in their branch except creating, editing and deleting roles, billing, Daraja credentials, school settings and the audit log. Keeps `roles.view` and `roles.assign`, so they can give staff in their branch the roles they themselves could grant |
| Accounts clerk | One branch | Learners view, payments (except refund and reverse), M-Pesa matching, receipts, balances and cash reports |
| Instructor | One branch | `dashboard.view_own`, `lessons.view_own`, `lessons.complete_own`, `lessons.note_own`, `learners.view_contact` for their own learners |
| Viewer | All branches | Read-only access to dashboards and reports, no personal ID numbers |

Platform templates for the DerevaDesk team: **Platform admin** (all `platform.*`), **Support** (schools view, support notes, impersonation with audit), **Billing** (schools view, plan changes, plans, invoices, matching subscription payments, trials, SMS credit).

## Permission catalogue (Proposed)

The full list the app checks. Each module is a row in `permission_modules`; each line is a row in `permissions`.

### School portals

| Module | Permissions |
| --- | --- |
| Dashboard | `dashboard.view`, `dashboard.view_all_branches`, `dashboard.view_own` |
| Branches | `branches.view`, `branches.create`, `branches.update`, `branches.delete`, `branches.restore` |
| Staff | `staff.view`, `staff.create`, `staff.update`, `staff.deactivate`, `staff.delete`, `staff.restore`, `staff.reset_password` |
| Roles | `roles.view`, `roles.create`, `roles.update`, `roles.delete`, `roles.assign` |
| Courses | `courses.view`, `courses.create`, `courses.update`, `courses.delete`, `courses.restore`, `courses.set_price`, `courses.manage_lesson_plan` (edit a course's lesson plan per type) |
| Learners | `learners.view`, `learners.view_contact`, `learners.view_id_number`, `learners.create`, `learners.update`, `learners.delete`, `learners.restore`, `learners.erase`, `learners.send_link`, `learners.export` |
| Enrolments | `enrolments.view`, `enrolments.create`, `enrolments.update`, `enrolments.change_status`, `enrolments.apply_discount`, `enrolments.transfer_branch`, `enrolments.record_test_result`, `enrolments.delete` |
| Payment plans | `payment_plans.view`, `payment_plans.create`, `payment_plans.update` |
| Payments | `payments.view`, `payments.record`, `payments.edit_reference`, `payments.reverse`, `payments.refund`, `payments.resend_receipt`, `payments.export` |
| M-Pesa | `mpesa.stk_push`, `mpesa.callbacks_view`, `mpesa.match`, `mpesa.unmatch`, `mpesa.dismiss`, `mpesa.credentials_manage` |
| Lessons | `lessons.view`, `lessons.view_own`, `lessons.book`, `lessons.update`, `lessons.reschedule`, `lessons.cancel`, `lessons.complete`, `lessons.complete_own`, `lessons.note_own`, `lessons.mark_missed`, `lessons.override_clash` |
| Diary | `diary.view_branch`, `diary.view_all_branches` |
| Instructors | `instructors.view`, `instructors.create`, `instructors.update`, `instructors.deactivate`, `instructors.delete`, `instructors.restore` |
| Vehicles | `vehicles.view`, `vehicles.create`, `vehicles.update`, `vehicles.set_off_road`, `vehicles.delete`, `vehicles.restore` |
| Compliance | `compliance.view`, `compliance.alerts_view`, `compliance.alerts_resolve`, `compliance.alerts_receive` (gets alert SMS; Owner and Branch manager templates), `compliance.school_licence_update` |
| Reports | `reports.cash_daily`, `reports.balances`, `reports.lessons_per_instructor`, `reports.lesson_progress`, `reports.collections_trend`, `reports.pass_rates`, `reports.export` |
| SMS | `sms.view_log`, `sms.send_manual`, `sms.templates_manage`, `sms.credit_view` |
| Settings | `settings.view`, `settings.manage`, `settings.branding_manage`, `settings.reminders_manage`, `settings.setup` (the set-up checklist after sign-up) |
| Subscription | `subscription.view`, `subscription.pay`, `subscription.change_plan`, `subscription.accept_terms`, `subscription.close` |
| Audit | `audit.view`, `audit.export` |

### Platform admin portal

| Module | Permissions |
| --- | --- |
| Schools | `platform.schools.view`, `platform.schools.create`, `platform.schools.update`, `platform.schools.suspend`, `platform.schools.reactivate`, `platform.schools.delete`, `platform.schools.restore`, `platform.schools.reopen_closed`, `platform.schools.impersonate` |
| Plans and billing | `platform.plans.view`, `platform.plans.manage`, `platform.invoices.view`, `platform.invoices.issue`, `platform.invoices.record_payment`, `platform.invoices.void`, `platform.payments.match`, `platform.schools.change_plan`, `platform.trials.extend` |
| SMS credit | `platform.sms_credit.view`, `platform.sms_credit.adjust` |
| Support | `platform.support.view`, `platform.support.notes_manage` |
| Lookups | `platform.lookups.view`, `platform.lookups.create`, `platform.lookups.update`, `platform.lesson_defaults.manage` (edit the per-class lesson plan defaults) |
| Platform staff | `platform.staff.view`, `platform.staff.create`, `platform.staff.update`, `platform.staff.deactivate`, `platform.staff.reset_password`, `platform.staff.assign_roles` |
| Platform roles | `platform.roles.view`, `platform.roles.create`, `platform.roles.update`, `platform.roles.delete` |
| System | `platform.health.view`, `platform.status_page.manage`, `platform.maintenance.toggle`, `platform.audit.view` |

Platform roles follow the same rules as school roles: nobody can give or take away a permission they don't hold, nobody can change their own roles, switch off their own account or edit a role they hold, and the locked Platform admin role always has every platform permission and can't be edited or deleted. At least one active platform user must always hold both `platform.staff.assign_roles` and `platform.roles.update`; a change that would leave nobody is refused. The seed sets up the three platform roles once; changes made in the portal survive later seeds.

`platform.schools.delete` is a soft delete: the school stops working at once but nothing is erased, and `platform.schools.restore` brings it back suspended. See [Self-serve and billing](14-self-serve-and-billing.md#platform-portal).

`learners.erase` removes a learner's personal details for good after a typed confirmation and a reason; payments and receipts stay. `subscription.accept_terms` is who accepts a new version of the terms and privacy policy for the school, and `subscription.close` closes the school's account. All three are sensitive, held by the owner only by default (the Branch manager template leaves them out), and `platform.schools.reopen_closed` lets platform staff reopen an account its owner closed while its data is kept. See [Privacy and consent](15-privacy-and-consent.md).

`platform.schools.impersonate` opens a school as a read-only support session by default, shows a banner while active, and writes the start and end to both the platform and the school audit log.

## Adding a permission

1. Add it to the permissions seed with its module, code, name and description.
2. Guard the route with the permission middleware and the service with a scope check.
3. Decide which default templates get it; existing schools' roles are not changed automatically, so the release note tells owners about the new permission.
4. Add a test that a user without it gets 403.

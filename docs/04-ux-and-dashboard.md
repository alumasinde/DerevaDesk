# UX and dashboard

Zinen already covers most features, so DerevaDesk has to win on speed of use, clear screens and self-serve set-up, not on a longer feature list. UK tools such as DrivoPilot and Drive School Pro set the bar: a drag-and-drop diary with clash checks, a mobile-first instructor view, and a pupil view to see lessons and pay.

## What to copy and what to do better

| Area | Competitors | DerevaDesk |
| --- | --- | --- |
| Diary | Drag-and-drop calendar with clash checks (DrivoPilot, Drive School Pro) | Same, by instructor or by car, with travel buffers between lessons |
| Instructor | Mobile-first day view | One screen: next lesson, call or WhatsApp the learner, mark done in one tap |
| Learner | Portal or app with progress and payments (Zinen, DrivoPilot) | No app or password: SMS link with a code, pay by STK push |
| Dashboard | Zinen says it shows branch, instructor and course performance; no detail public | Built around what an owner acts on today (below) |
| Set-up | Zinen sets up each school | Sign up, pick classes, add cars and instructors in under 15 minutes |

No user reviews of these dashboards were available, so the comparison rests on the vendors' own descriptions ([Zinen](https://zinentechnologies.com/services/driving-school-management-system/), [DrivoPilot on Capterra](https://www.capterra.com/p/10049713/DrivoPilot/), [Drive School Pro on G2](https://www.g2.com/products/drive-school-pro/reviews)).

## UX rules

- Every list has search, filters and paging that update in place, with the filter kept in the URL.
- Common jobs take three taps or fewer: enrol a learner, record a payment, book a lesson.
- Phone first: every screen works on a 360 px wide Android phone, with large tap targets.
- Money is shown the same way everywhere: KES with commas, balances in red only when overdue.
- Empty states explain the next step, such as "No cars yet. Add your first car."
- English first, with a Swahili option for learner SMS and the learner page.
- No full page reloads for search, filters, paging, forms or row actions (see [UI components](05-ui-components.md)).
- Errors are plain sentences with a way back, never a stack trace or a blank page.
- Dark mode and keyboard shortcuts for office staff come later.

### Formatting rules (Proposed)

| Thing | Format |
| --- | --- |
| Money | `KES 12,500` with no decimals unless the amount has cents |
| Dates | `16 Dec 2026`; with time, `16 Dec 2026, 14:30` (24-hour) |
| Time zone | Shown in Africa/Nairobi (EAT, UTC+3) |
| Phone | Stored as `2547XXXXXXXX`, shown as `0712 345 678` |
| Plates | Upper case with a space, `KDA 123A` |
| People's names | `First Middle Last` in full; `First Last` in tight lists and SMS; sorted by last name |

## Owner dashboard

The dashboard answers three questions in order: is money coming in, is today running, and is the school compliant.

1. **Top row, four numbers:** collected today, collected this month against last month, total balances owed, and learners active.
2. **Needs action:** overdue balances, unmatched M-Pesa payments, expiries in the next 30 days, and branches below two instructors, each a click away from the fix.
3. **Today:** lessons booked, done and missed, by branch, with cars off the road.
4. **Trends:** a 12-week line of collections and new enrolments, and pass rate by instructor once test results are recorded.
5. **Branch table:** one row per branch with revenue, balances, lessons and an alert count; click to filter the whole dashboard to that branch.

The branch manager gets the same layout limited to one branch; the instructor gets only the day view.

On wide screens Needs action and Today sit side by side under the four numbers. Each Needs action row has an icon coloured by urgency, a badge with the date or state, and a link straight to the fix (update the car or instructor, add an instructor, see who owes, match a payment).

Each dashboard block loads as its own HTMX fragment, so a slow query in one block does not hold up the page, and the branch filter reloads only the blocks.

## Screens by portal (Proposed)

| Portal | Screens |
| --- | --- |
| Branch office | Day view, learners list, learner record (enrolments, balance, payments, lessons), enrol learner, record payment, unmatched payments, diary, cars, instructors, reports |
| Instructor | Today (next lesson first), week, learner card with call and WhatsApp buttons, mark done with note |
| Learner | Balance and pay button, lessons done and left, next lesson, test date, receipts |
| Owner | Dashboard, branches, staff, courses and prices, compliance, settings (school details, Paybill or Till, SMS sender) |
| Platform admin | Schools, trials, plans and invoices, SMS credit, support notes, system health |

## Onboarding (self-serve set-up, Proposed flow)

Target: a new school is ready to enrol its first learner in under 15 minutes.

1. Sign up with school name, the owner's first and last name, and phone; confirm by SMS code.
2. Pick licence classes taught and set course prices (defaults offered).
3. Add the first branch, cars and instructors.
4. Add the Paybill or Till (can be skipped and done later; manual payments work without it).
5. Enrol a first learner, guided by the empty state.

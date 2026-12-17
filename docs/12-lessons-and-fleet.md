# Lessons and fleet (phase 3)

This doc sets the rules for cars, instructors, lesson booking, the diary, the instructor phone view and the learner link. It adds detail to [Features](03-features.md), [UX and dashboard](04-ux-and-dashboard.md) and the [Data model](06-data-model.md); where those are silent, this doc decides.

## Cars

- A car belongs to one branch and one licence class (the class a learner trains for in it).
- Plates are stored and shown upper case with one space between the letters and the digits: `kda123a` becomes `KDA 123A`. A plate is unique among a school's cars that are not deleted.
- Insurance and inspection expiry dates are optional at first, so a school can add its cars in minutes. A car whose insurance or inspection has run out on the lesson date can't be booked; the message names the date.
- "Off the road" (`vehicles.set_off_road`) is the car's `is_active = 0`. Such a car stays in lists but can't be booked.
- The car list shows expiries due within 30 days in warning colours and past expiries in danger colours.

## Instructors

- An instructor is a staff member (a user) with an instructor record: branch, NTSA instructor licence number, licence expiry, and the licence classes they may teach (`instructor_licence_classes`). Add the person under Staff first, usually with the Instructor role, then add the instructor record.
- One instructor record per user in a school. Deactivating (`instructors.deactivate`) keeps their past lessons but stops new bookings.
- An instructor whose licence has expired on the lesson date can't be booked.

## Lesson booking

- A lesson belongs to one enrolment, so it counts against that course's lessons. The branch is the enrolment's branch.
- The instructor must teach the course's licence class. The car must be of the course's licence class, on the road, and insured and inspected on the lesson date. Instructor and car must be in the lesson's branch.
- A lesson lasts 15 minutes to 4 hours and is entered as a local date, start time and length. Times are stored in UTC.
- Lessons can only be booked for enrolments that are active.

## Lesson types and course plans

Lesson types come from `lesson_types`, where each value carries three rule flags. Booking reads the flags; there is no "if type == practical" logic, so a new type picks up the right rules by its flags.

|| `needs_vehicle` | `needs_pdl` | `counts_toward_course` |
| --- | --- | --- | --- |
| theory | 0 | 0 | 1 |
| yard | 1 | 0 | 1 |
| practical | 1 | 1 | 1 |
| mock_test | 1 | 1 | 0 |

- `needs_vehicle` 0 (theory) books without a car; everything else needs one.
- `needs_pdl` 1 (practical, mock test) needs a valid provisional licence on the learner, unexpired on the lesson date. Booking without one is refused, and a user with `lessons.override_pdl` can force it with a reason, which is audited. Yard work happens off the public road before the PDL is applied for (Rule 27 / Fourth Schedule of LN 28 of 2020), so `needs_pdl` is 0.
- `counts_toward_course` 0 (mock test) means the type is assessed but is not part of the course's lesson count.

A course's lesson plan is one row per type in `course_lesson_plans` (for example 6 theory, 8 yard, 16 practical). `courses.lessons` is a cached total: the sum of plan rows whose type counts toward the course, rewritten whenever the plan is saved. Everywhere that shows "lessons included" keeps reading it. `courses.theory_hours` is deprecated and kept for history only.

`licence_class_lesson_defaults` is a platform table of suggested plan rows per licence class. A new course's plan form opens filled from its class's defaults; schools then edit their own plan. The NTSA Fourth Schedule (LN 28 of 2020) sets statutory training hours, not lesson counts, so the seeded values are typical commercial packages that satisfy the split (Class A rides 1:3 yard to road; Class B sells a 30-session course). Schools adjust their own plans.

Editing a course's plan needs `courses.manage_lesson_plan`, separate from `courses.update`, so a school can let clerks maintain course names and prices while only managers change the lesson mix. The plan rows replace themselves on save; the per-type `minutes_per_lesson` is optional and falls back to the length entered when booking.

### Progression rules when booking

- `needs_pdl` types are refused without a valid PDL (the gate above).
- Booking a `needs_pdl`, `counts_toward_course` lesson (a road lesson) while the enrolment's theory lessons are not all done follows the `road_before_theory` school setting: `warn` (default) lets it through with a warning shown on the booking; `block` refuses it. Set in School settings.
- Booking more lessons of a type than the plan has is allowed but the lesson is flagged `is_extra` and the form warns "extra lesson, not in the course", so the school can bill it separately.
- When every counted plan lesson is done, the learner's Progress tab suggests booking a mock test.
- Setting an NTSA test date on the enrolment warns (never blocks) when no mock test is done yet, or the best mock score is under 70.

### Clash checks and travel buffers

- A new or moved lesson clashes when the same instructor, the same car or the same learner already has a booked or done lesson that overlaps it.
- For the instructor and the car, the overlap includes the school's **travel buffer**: a number of minutes kept free before and after each lesson for getting from one learner to the next. It is the `lesson_buffer_minutes` setting (default 15, 0 to 120), set in School settings. Learners get no buffer.
- A clash is refused with a plain message naming it, for example "Peter Otieno already has a lesson from 10:00 to 11:00 with Sample Person (with the 15-minute travel buffer)."
- A user with `lessons.override_clash` (sensitive) sees a "Book anyway" box. Booking over a clash is written to the audit log with the clash it overrode.
- The check and the save run in one transaction that locks the instructor's and the car's rows, so two people booking the same slot at once can't both succeed.

### Lesson states

| Action | Permission | Notes |
|---|---|---|
| Book | `lessons.book` | Status booked |
| Move (time, instructor or car) | `lessons.reschedule` | Same checks as booking; done, missed and cancelled lessons can't move |
| Change type or note | `lessons.update` | |
| Mark done | `lessons.complete`, or `lessons.complete_own` for the instructor's own lessons | Optional progress note |
| Add a note to own lesson | `lessons.note_own` | |
| Mark missed | `lessons.mark_missed` | |
| Cancel | `lessons.cancel` | Frees the slot |

Staff with `lessons.view` see lessons in their branches. An instructor with `lessons.view_own` sees only lessons where they are the instructor.

## Diary

- `/s/{slug}/app/diary` shows one day, with a column per instructor or per car (a switch at the top) and a row for each half hour from 06:00 to 20:00. Lessons sit in their column in the status colours (booked info, done success, missed warning, cancelled asphalt).
- Scope: `diary.view_all_branches` sees every branch; `diary.view_branch` sees the branches it is assigned in. A branch picker narrows the view.
- Drag and drop: with `lessons.reschedule`, a booked lesson can be dragged to another time (in 15-minute steps) or another column. The drop runs the same clash checks; a refused move shows the message and the lesson goes back. On a phone, the lesson's Move form does the same job.
- An empty slot links to the booking form with that time, and the instructor or car, filled in.

## Instructor phone view

- `/s/{slug}/app/today` is the instructor's home: today's lessons with the next one first, then the coming week.
- Each lesson shows the time, learner, car and type, with Call (`tel:`) and WhatsApp (`https://wa.me/254…`) buttons, and Mark done with an optional note in one tap.
- An instructor who only holds `dashboard.view_own` is sent here from the dashboard.

## Learner link

- Staff with `learners.send_link` send a learner their link by SMS from the learner page. The link is `/s/{slug}/l/{token}`: a random 32-byte token, stored only as its SHA-256 hash, valid for 30 days. Sending a new link ends the old one.
- Opening the link asks for a 6-digit code, sent by SMS to the learner's phone on file (SMS type one-time code). A code is valid for 10 minutes and allows 5 tries; codes and tries are rate limited by IP as well. The code is stored as a hash.
- After the right code, the learner sees their own enrolments for 30 minutes in that browser: balance, a Pay button (STK push to their phone, up to the balance), lessons done and left, the next lesson and the NTSA test date. Nothing else about the school or other learners is reachable from the link.
- Learners have no account and no roles; the link and the code are their access.

## Settings added

| Key | Default | Meaning |
|---|---|---|
| `lesson_buffer_minutes` | 15 | Travel buffer kept free around each lesson for the same instructor or car |
| `road_before_theory` | warn | What happens when a road lesson is booked before the enrolment's theory lessons are done: `warn` shows a warning and books it, `block` refuses |

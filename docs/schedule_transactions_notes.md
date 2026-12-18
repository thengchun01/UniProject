# Schedule & Transactions — developer notes

> Additive subsystem (0.4.x). The old classroom scheme (`users.classroom`,
> `classroom_status`, `classroom_settings`, `teacher/teacher_classroom.php`,
> `student/student_classroom.php`) is untouched and still works.

## Purpose

- **Schedule** (`schedule.php`): week timetable of lessons (Mon–Sat, 30-min
  slots, weekday 9am–10pm, Sat 9am–6:30pm, Sun closed), lesson CRUD, teacher
  availability, repeat series.
- **Transactions** (`transactions.php`): per-student-per-lesson fee rows with
  totals, payment/commission status, proof upload/delete with audit log,
  commission defaults.

## Timezone

Schedule dates and lesson times are Malaysian wall-clock values (Asia/Kuala_Lumpur, UTC+08:00). The shared PHP configuration sets this timezone explicitly, so current-day selection, lesson countdowns and scheduling requests do not depend on the EC2 server's operating-system timezone. Lesson auto-completion compares against an explicit Malaysian local timestamp. The MariaDB session timezone and existing stored dates are not changed by this update.

## Database (import after `psm_schema.sql`)

`database/psm_lessons.sql` creates, without touching existing tables:

| Table | One row per | Key columns |
|---|---|---|
| `lessons` | scheduled lesson | `teacher_id` (nullable = Unassigned), `lesson_date`, `start_time`, `end_time`, `status` (`SCHEDULED`/`COMPLETED`/`CANCELLED`), `recurrence_group` (repeat series tag, nullable), per-lesson `commission_type`/`commission_value` override, `commission_status`, `commission_proof_path` |
| `lesson_enrollments` | student in a lesson | `lesson_id`, `student_id` (unique pair), `fee_amount`, `payment_status` (`UNPAID`/`PENDING`/`PAID`), `proof_path`, `proof_uploaded_at` |
| `commission_settings` | global default | single `'default'` row: `commission_type` (`PERCENT`/`FIXED`), `commission_value` |
| `teacher_commission` | per-teacher override | `teacher_id` PK, type, value |
| `proof_logs` | every proof upload/delete | `kind` (`FEE`/`COMMISSION`), `lesson_id`, `enrollment_id`, `file_path`, `action`, `performed_by`, `created_at` (date log) |

Proof files live in `uploads/proofs/` (hashed names, 5MB cap,
jpg/png/webp/pdf); the DB stores paths only. `.htaccess` denies PHP
execution there.

Commission resolution (see `Lessons::resolveCommission()`): lesson override
→ teacher override → global default. Payout = percent of lesson fee total,
or fixed amount.

## Roles (all enforced server-side, never client-side)

| | ADMIN | TEACHER | STUDENT |
|---|---|---|---|
| Schedule | full CRUD, all lessons | own lessons + availability editor | own enrolments, read-only |
| Transactions | full edit, proofs, defaults | own rows, read-only | own rows, read-only |
| Mutations | all `api/*` below | none (403) | none (403) |

## API (`api/`, JSON `{success, data|error}`)

- `lessons_save.php` — `create` (single + repeat), `update`, `delete`,
  `delete_group` (whole repeat series). COMPLETED is rejected while end time
  is in the future; past SCHEDULED lessons auto-complete on page load
  (`Lessons::autoCompletePast()`).
- Repeat modes: `once` | `weekly` | `biweekly` | `monthly`, with
  `repeat_until` (YYYY-MM) or legacy `repeat_count`. Unusable dates are
  skipped and reported, capped at 24. Repeat-from-existing sends `skip_base`
  + `join_group` + `base_lesson_id` so clones join the original series
  instead of duplicating it.
- `enrollments_save.php` — `add`, `set_fee`, `set_payment`,
  `set_commission_status`, `set_lesson_fees` (one fee for all students),
  `remove` (deletes proof file, keeps log rows).
- `proof_upload.php` / `proof_delete.php` — admin-only, every action logged.
- `commission_save.php` — `default` + per-`teacher` rates.
- `save_settings.php` (extended) — `user_settings` JSON now also carries
  teacher `availability` (`[{dow: 1-6, start, end}]`); partial updates never
  wipe piano keybinds.

## Frontend notes

- Pages: `schedule.php`, `transactions.php`; styles
  `assets/css/schedule.css` (`.sched-*`), `assets/css/transactions.css`
  (`.txn-*`); shared header/footer, design tokens per skill `psm-web-style`.
- All user-facing dialogs go through `assets/js/psm-modal.js` (`PSMModal`
  prompt/select/confirm/alert/toast, loaded globally from
  `includes/footer.php`); do not use native `alert`/`confirm`/`prompt` in
  app code. Success-then-navigate flows toast first and reload after ~0.9s
  so the message is seen.
- Account page (`account.php`): credentials + Schedule/Transactions highlight
  cards are primary; tutorial/game summaries sit under Learning activity.
- Timetable chips show time/duration/title, student names, teacher (or
  Unassigned), status; student-less lessons are red-flagged everywhere.

## Known limitations

- Server timezone drives auto-complete; Series Paid column is read-only by
  design (edit per-student fees instead); payment status on the schedule page
  is read-only (set it in Transactions); empty lessons are flagged, never
  auto-deleted.

## Schedule filtering

The timetable and monthly Classes table share the same role, teacher, student, course and status predicates; the monthly query only changes the date range. Series identifiers, names, edit targets and frequency ranges originate from matching monthly lessons. Whole-series editing/financial metadata retain their existing semantics for matching classes. Next/current class and today's navigator remain independently role-scoped (not affected by browsing filters). Clearing filters restores all role-visible classes, including genuinely unassigned classes for administrators.

## Transaction proof display

All transaction detail and ledger proof links use the authenticated api/view_proof.php endpoint. Direct access to uploads/proofs remains blocked. PHP-only configuration must not emit trailing whitespace: this corrupts binary image responses. The viewer discards bootstrap output, validates the authorized stored file and sends exactly its bytes with the detected MIME type and matching Content-Length. Missing or unreadable files return a diagnostic only after the account's access is checked. Migrating SQL records alone does not transfer uploads/proofs; restore missing files from the corresponding upload backup.

## Monthly commission calculation

Fixed RM remains per billed lesson; percentage uses the monthly student fee allocated once across enrolled occurrences. The shared calculator compares the configured payout to the universal minimum over a class/month/teacher payout, separately for genuinely distinct configured rate buckets. It selects the entire custom or default payout for each bucket, never switching modes occurrence by occurrence within a uniform rate. If the default wins, the UI labels it as the default minimum. Schedule displays the selected month only; Transactions, transaction details and both Manage finance views use the same calculator. No payment statuses or proof records are changed. Existing paid totals are still calculated from current rates, not immutable historic payout snapshots.

### Course-request teacher matching (2026-12-18)

The approval page (`course-request-schedule.php`) lists each overlapping teacher or student class by title, lesson ID, date and time. The next-slot search in `TeacherEligibility` considers quarter-hour starts after the chosen start, within the next 28 days, restricted to the student's preferred weekdays and school hours. It checks the requested duration and every weekly occurrence through the end of the proposed start month against both timetables and declared teacher hours. An unset weekly availability is explicitly labelled as timetable-only. Suggested times are not reservations; **Use this time** recalculates teacher matching, and `ClassService` still rejects current clashes during transactional approval.

Administrators may grant course permission directly in the comparison table, subject to confirmation. The separate CSRF-protected POST action validates the open request, teacher role and active course inside a transaction, and records approval/reviewer fields in the existing `course_teachers` table; it never schedules a class. Final request approval also prompts for confirmation. No database migration beyond existing teaching permissions is needed. Run `php tests/teacher-eligibility.php` for the slot/conflict regression cases, then test both confirmations (including Cancel) and the refreshed teacher list against a disposable database.

### New Class — advisory teaching hours (2026-12-18)

Weekly teacher availability is optional for admin scheduling. The default shared class checks no longer block creating, moving, reassigning or repeating a class solely because it is outside a teacher's preferences. Real teacher/student lesson overlaps and school opening hours remain enforced transactionally. The New Class form uses the admin-only read-only `get_schedule_advice` action in `api/series_save.php` to check every proposed weekly occurrence, list clashes by class title/ID/date/time, and recommend a same-duration time within the next 28 days. The closest preferred-hour time on the selected date is tried first, then later school days; a timetable-only alternative is identified as such when appropriate. A suggestion can change the start weekday/month; the draft retains course, teacher, students, fees and commission when the timetable navigates to a different week. Suggestions are not reservations. No new tables are required.

Regression: run `php tests/teacher-eligibility.php`. In a disposable database, choose a teacher whose preferred hours exclude the selected slot, verify that the original time can still save if free, test applying a suggested time across weeks with multiple students, and confirm both teacher/student overlaps still fail to save.

### Course catalogue deletion (2026-12-18)

Administrators can permanently delete unused courses from the expanded course card, after a confirmation. The action requires a valid session CSRF token and a transaction. Existing lessons (including cancelled and legacy title-linked lessons), enrolled students and student course requests of any status prevent deletion; administrators can deactivate those courses instead. Links granting teachers permission to teach an otherwise unused course are removed with the course. No lesson, user, fee or transaction is deleted. Course creation/changes and student requests acquire the parent course row lock before creating a reference, avoiding orphan references if deletion happens concurrently. No migration is required. Verify on a disposable database: cancel confirmation; delete an unused course; attempt deletion of a used course; check that deactivation, course editing, class creation and student requests still work.

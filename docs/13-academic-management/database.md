# Database

Four additive migrations. No earlier migration was edited. Every new table is school-owned: it has `school_id` (FK to
`schools`, restrict on delete), a `UNIQUE (id, school_id)` key, and composite foreign keys `(x_id, school_id)` to
every school-owned parent, so a row can never point at another school's record. Stream references use
`(class_stream_id, school_class_id)`, so a stream always belongs to the row's class. Nothing important cascades on
delete: parents are `restrict`, and user references (`created_by`, `recorded_by` and so on) are `set null`.

Where a nullable column takes part in a uniqueness rule, a virtual column replaces the `NULL`: `stream_key =
IFNULL(class_stream_id, 0)`, and `open_key` or `live_student_id` are `NULL` for history rows so only current rows are
constrained. CHECK constraints are added on MySQL only.

## `2026_12_28_000001_extend_academic_structure`

| Table | Change |
|---|---|
| `grading_bands` | adds `grade_point DECIMAL(4,2) NULL`, CHECK `grade_point >= 0` |
| `teaching_assignments` | adds `class_stream_id`, `starts_on`, `ended_on`, `end_reason`, `created_by`, `ended_by`; virtual `stream_key`, `open_key`; replaces `teaching_assignments_unique` with `teaching_assignments_open_unique (staff_member_id, school_class_id, stream_key, subject_key, open_key)`; FK `(class_stream_id, school_class_id)`; CHECK `ended_on >= starts_on` |
| `school_calendar_events` | new: `public_id`, `academic_year_id` (composite FK, nullable), `title`, `event_type`, `starts_on`, `ends_on`, `is_school_closed`, `description`, `created_by`, `updated_by`; index `(school_id, starts_on, ends_on)`; CHECK `ends_on >= starts_on` |

Rolling back deletes ended teaching assignments (history rows), because the old unique key cannot hold them. This is
stated in the migration. The CHECK constraints are dropped with `DROP CONSTRAINT`, which MariaDB and MySQL 8.0.19+
accept (`DROP CHECK` is MySQL only and failed on the MariaDB 10.4 development server; `down()` was corrected during
Phase 10 before any commit; `up()` is unchanged).

## `2026_12_28_000002_create_promotion_and_attendance_tables`

| Table | Purpose | Unique keys and indexes |
|---|---|---|
| `promotion_batches` | One promotion run: years, optional class, counts per decision, exclusions (JSON), notes, who and when | `public_id`; index `(school_id, performed_at)` |
| `student_promotions` | One student's move: source and target enrolment, decision, source and target class and stream, reason, who | `from_enrolment_id`, `to_enrolment_id`; index `(school_id, student_id)` |
| `attendance_sessions` | A register: class or stream, date, term and year, who took it and when | `(school_class_id, stream_key, session_date)`; `public_id`; indexes `(school_id, session_date)`, `(school_id, academic_term_id, school_class_id)` |
| `student_attendance` | A student's mark on a register, with the enrolment it belongs to | `(attendance_session_id, student_id)`; index `(school_id, student_id)` |
| `staff_attendance` | A staff member's day: status, arrival, departure, remarks | `(staff_member_id, attendance_date)`; index `(school_id, attendance_date)`; CHECK `departed_at >= arrived_at` |
| `attendance_corrections` | Every change to a student or staff mark: old and new status, reason, who, when | index `(school_id, created_at)`; CHECK exactly one of `student_attendance_id`, `staff_attendance_id` |

## `2026_12_28_000003_create_examination_tables`

| Table | Purpose | Unique keys and indexes |
|---|---|---|
| `examination_types` | The school's examination types | `(school_id, name)` |
| `examinations` | An examination in a term: type, year, term, grading system, dates, status | `(academic_term_id, name)`; `public_id`; index `(school_id, academic_year_id, status)`; CHECK `ends_on >= starts_on` |
| `assessment_components` | Weighted parts: name, maximum score, weight, order | `(examination_id, name)`, `(examination_id, sort_order)`; CHECK `max_score > 0`, `0 < weight <= 100` |
| `examination_papers` | The schedule: class or stream, subject, date, times, venue, marks teacher, marks status | `(examination_id, school_class_id, stream_key, subject_id)`; `public_id`; index `(school_id, paper_date)`; CHECK `ends_at > starts_at` |
| `assessment_marks` | A student's mark for one component of one paper: score, status, who entered and changed it | `(examination_paper_id, student_id, assessment_component_id)`; index `(school_id, student_id)`; FKs `(examination_paper_id, examination_id)` and `(assessment_component_id, examination_id)` keep both in the same examination; CHECK score set only when scored |
| `assessment_mark_revisions` | Every change to a mark: old and new score and status, reason, who, when | – |
| `result_publications` | Each publication: version, incomplete flag and reason, who and when, withdrawal | `(examination_id, version)`; virtual `current_examination_id` unique: one current publication per examination |
| `examination_results` | Published subject results: score, components (JSON), complete, exempt, grade code, description, remark, point, pass, position | `(result_publication_id, student_id, subject_id)`; indexes `(school_id, student_id)`, `(examination_id, school_class_id, subject_id)`; CHECK `0 <= score <= 100` |
| `report_cards` | A student's card: version, status, remarks (class teacher, head, subjects as JSON), snapshot (JSON), publication, withdrawal | virtual `live_student_id` unique with `examination_id`: one draft or published card per student; `(examination_id, student_id, version)`; `public_id`; index `(school_id, academic_term_id, school_class_id)` |

## `2026_12_28_000004_create_timetable_tables`

| Table | Purpose | Unique keys and indexes |
|---|---|---|
| `timetable_periods` | Time slots of the day, breaks included | `(school_id, name)`, `(school_id, sort_order)`; CHECK `ends_at > starts_at` |
| `timetable_rooms` | Rooms with code, capacity, status | `(school_id, name)` |
| `timetable_entries` | A lesson: term, weekday (1–7), period, class or stream, subject, teacher, room, notes | class slot `(academic_term_id, weekday, timetable_period_id, school_class_id, stream_key)`; teacher slot `(…, staff_member_id)`; room slot `(…, timetable_room_id)`; index `(school_id, academic_term_id)`; CHECK `weekday BETWEEN 1 AND 7` |

The teacher and room slot keys ignore `NULL`, so lessons without a teacher or room are not constrained. A whole-class
lesson against a stream lesson in the same slot is not caught by the class key (different `stream_key`); the service
checks it before saving.

## Designed tables not built

- `attendance_settings`: the attendance settings are kept in `school_settings` (category `attendance`), as since Phase 8.
- `student_assessments`: built as `assessment_marks` with `assessment_mark_revisions`.
- `timetable_versions`: one timetable per term; a term's timetable can be copied to another term. Versions are not kept.

## Checks run

- `php artisan migrate` on the test database (`sms_saas_testing`) and through every test run (`RefreshDatabase`).
- `tests/Feature/Schema/MigrationsTest.php` expects the new tables and columns.
- Rollback and the development database: see [testing.md](testing.md#migrations).

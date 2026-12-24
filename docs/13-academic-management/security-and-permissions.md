# Security and permissions

## New permissions

Added to `App\Enums\Permission` and synced to the roles by `php artisan access:sync`. Earlier permissions used by this
phase: `attendance.view`, `attendance.record`, `attendance.correct`, `examinations.manage`, `results.publish`,
`reports.view`, `teachers.view` and `school.settings.manage`.

| Permission | Allows |
|---|---|
| `academics.all_classes` | Work with every class. Without it, a user reaches only the classes and subjects they teach |
| `students.promote` | Preview and apply promotions, and see promotion batches |
| `teaching_assignments.manage` | Assign, reassign and end teaching assignments |
| `staff_attendance.view` / `.record` / `.correct` | See, record and correct staff attendance |
| `examinations.view` | See open and published examinations and the papers the user may work on |
| `marks.enter` | Enter marks on papers the user teaches or is the marks teacher of |
| `marks.correct` | Change submitted marks (with a reason) and reopen a paper |
| `results.view` | See published results and published report cards of the user's classes |
| `report_cards.remark` | Write remarks on draft report cards (class teacher, subject, head as allowed below) |
| `timetable.view` / `.manage` | See the timetable; set up periods and rooms and edit lessons |
| `calendar.view` / `.manage` | See the school calendar; add, change and remove events |

## Default roles

Only the academic permissions are shown. Changes from Phase 9 are additions; nothing was removed from any role.

| Role | Academic permissions |
|---|---|
| Proprietor, Headteacher | all of the above |
| School Administrator | all classes, promote, teaching assignments, staff attendance (all three), examinations view, marks enter, results view, report card remarks, timetable view and manage, calendar view and manage, attendance (all three), reports |
| Assistant Headteacher | all classes, staff attendance view, examinations view and manage, marks correct, results view, report card remarks, timetable view, calendar view, attendance view and correct, reports |
| Examination Officer | all classes, examinations view and manage, marks enter and correct, results view and publish, timetable view, calendar view, reports |
| Teacher, Class Teacher | examinations view, marks enter, results view, report card remarks, timetable view, calendar view, attendance view and record |
| Subject Teacher | as Teacher, without attendance record |
| Accountant, Bursar | calendar view, reports view |
| Admissions Officer, Inventory Officer | calendar view |
| Non-teaching Staff, Parent, Student | none |

The School Administrator holds every teaching permission because invitations and membership changes refuse a role
that has permissions the actor lacks. Without `marks.enter` and `report_cards.remark` an administrator could not
invite a teacher or suspend, revoke or change a teacher's employment status. With `academics.all_classes` this lets
the administrator enter marks on any paper that is still pending and write remarks on any draft report card. Creating
and opening examinations, correcting submitted marks and publishing results stay with the examination roles. A school
that does not want this can remove the two permissions from its School Administrator role, but that administrator
then cannot invite or manage teachers.

The head's remark on a report card needs `results.publish` as well as `report_cards.remark`, so only the Proprietor
and Headteacher write it by default. Teacher roles have no `reports.view`, `teachers.view` or dashboard permission,
which is unchanged from Phase 9.

## Teacher scoping

`App\Services\Academic\TeacherScope` is built per request from the current school's records:

- `academics.all_classes` reaches every class.
- Anyone else reaches the classes and streams they are **class teacher** of, and their **open teaching
  assignments** (class, stream, subject; an assignment without a subject covers the whole class).
- A user without a staff record in the school reaches nothing.

It is applied in the services and in the queries of the pages: registers, marks sheets, examination papers, results
by class and subject, report cards, a student's results and attendance, the timetable (a teacher sees their own by
default) and class-level reports. A teacher who changes a class id in a URL or filter gets "not found" or an empty
result, never another class's records.

## Tenant isolation

- Every Phase 10 model uses `BelongsToSchool`; the global scope fails closed when no school is resolved.
- URL bindings are resolved through that scope, so another school's examination, register, report card, calendar
  event, promotion batch, timetable lesson or staff attendance entry is "not found" (tested for GET, PUT, POST and
  DELETE in `AcademicHttpTest`).
- `school_id` is never read from the request: services take it from `SchoolContext`. Ids in the request (classes,
  streams, subjects, teachers, rooms, terms, students) are looked up through the school scope and checked against each
  other (a stream of the class, a subject taught in the class, a term of the year).
- Composite foreign keys `(x_id, school_id)` stop the database from storing a cross-school reference even if a
  service were wrong.
- Spatie team context: the existing middleware sets it from the resolved school on every request. This phase does not
  cache permissions or scopes across requests.

## Unpublished results

- Computed results before publication, and the readiness check, are only for `results.publish` and
  `examinations.manage` holders. Draft examinations are hidden from everyone else (404).
- `results.view` shows published results only.
- Draft report cards (created when results are published) are visible to managers and to remark writers for their
  own classes, so remarks can be written. Published cards are visible to `results.view` holders for their own
  classes. Withdrawn cards are visible to no one. Parents and students have no access in this phase.
- A published card is a frozen snapshot: later corrections to marks, grading or names do not change it.

## Audit events

Recorded with `AuditLogger` in `school_audit_logs`, with the actor and school:

- Years and terms: `academic_year.created`, `.updated`, `.activated`, `.closed`, `.deleted`;
  `academic_term.activated`, `.closed`.
- Promotion: `promotions.completed` and one event per student (`students.promoted`, `.repeated`, `.graduated`,
  `.excluded`).
- Teaching assignments: `teachers.assignment_added`, `.assignment_reassigned`, `.assignment_removed`.
- Attendance: `attendance.recorded`, `attendance.corrected`, `staff_attendance.recorded`, `staff_attendance.corrected`.
- Examinations: `examinations.created`, `.updated`, `.deleted`, `.opened`, `.reverted_to_draft`, `.type_created`,
  `.type_updated`, `.type_deleted`, `.paper_added`, `.paper_updated`, `.paper_removed`, `.papers_generated`.
- Marks: `marks.entered`, `marks.corrected`, `marks.submitted`, `marks.reopened`.
- Results and cards: `results.published`, `results.withdrawn`, `report_cards.published`, `report_cards.remarked`.
- Timetable: `timetable.period_saved`, `.period_deleted`, `.room_saved`, `.room_deleted`, `.lesson_saved`,
  `.lesson_removed`, `.term_copied`.
- Calendar: `calendar.event_created`, `.event_updated`, `.event_deleted`.
- Grading: `grading.system_updated` now includes grade points.

Audit metadata holds names, counts and reasons. It never holds marks of individual students, passwords or tokens. The
detailed history of marks and attendance is in `assessment_mark_revisions` and `attendance_corrections`.

## Rate limits

Recording attendance (60 per minute), saving marks (60), the timetable clash check (120), report card PDFs (30) and
applying a promotion (10).

# Modules

Paths are relative to `app/` (PHP) and `resources/js/pages/school/` (pages). Every service re-checks the permission
named on its route, and every model is school-scoped (`BelongsToSchool`), so a record of another school is "not
found". Validation rules live on the services (`Service::rules()`), as elsewhere in the school module.

Shared pieces used by several modules:

- `Services/Academic/AcademicPolicy` reads Settings → Academic policies and the attendance settings, on every call.
- `Services/Academic/TeacherScope` decides which classes, streams and subjects a user reaches (see
  [security-and-permissions.md](security-and-permissions.md#teacher-scoping)).
- `Http/Controllers/School/Concerns/PresentsAcademics` shapes terms, classes and teachers for the pages.
- Components in `resources/js/components/academics/`: `term-select`, `class-stream-fields`, `status-picker`,
  `register-sheet`, `examination-form`, `calendar-event-form`, `timetable-grid`, `lesson-dialog`, `page-errors`.

## Academic years and terms

Built in Phase 8 (`AcademicCalendarService`, Settings → Academic years) and extended, not replaced:

- **Overlap validation, activation and closing** already existed: one active year and one active term per school,
  terms inside their year, no overlapping years or terms.
- **Deleting** (new): only a planned year that nothing refers to: no enrolments, students admitted into it, calendar
  events, promotions from or into it, attendance registers or examinations, and no registers, examinations, report
  cards, timetable lessons or SMS wallet entries in its terms. A used year must be closed instead; the message lists what uses it. The page shows the Delete button only for planned
  years and the service checks again.
- **Current indicators** (new): the year and the term whose dates include today are marked "Current dates" and
  "today". This is separate from the active status, which a school sets itself.
- Years and terms do not depend on the subscription: nothing in this phase reads or changes subscription records.

## Promotion

`Services/Academic/PromotionService`, `Http/Controllers/School/Academic/PromotionController`, models
`Academic/PromotionBatch` and `Academic/StudentPromotion`, pages `promotions/{index,preview,show}`.

1. **Preview** (`GET /school/promotions/preview`): choose the year that ends, the year to promote into, and optionally
   one class or stream. Every active enrolment of the ending year is listed with a proposed decision:
   - *eligible*: promote to the first active class with a higher level (the same stream name when one exists);
   - *final class*: graduate;
   - *exceptional*: flagged for a manual decision, when the student is suspended, or below the school's minimum
     average (published results of the year) or minimum attendance (registers of the year). With no minimum set,
     nothing is checked. Flagged students are proposed as *excluded* until someone chooses otherwise;
   - *ineligible*: already enrolled in the target year. They are proposed as excluded and cannot be promoted again.
2. **Decisions**: each student can be promoted (any later class and stream), kept back (repeat, optionally in another
   stream), graduated or excluded (left out, with a reason). Excluded students stay enrolled in the ending year.
3. **Confirmation**: a dialog states the counts. `POST /school/promotions` applies every decision in one transaction
   under the school lock. If any student fails a check, nothing is saved and every problem is listed.
4. **Result**: a batch page (`/school/promotions/{batch}`) with counts, each student's movement, the exclusions with
   reasons, who ran it and when. Batches are listed on the index.

Enrolments are written only through `EnrolmentService` (`progressLocked`, `graduateLocked`): the old enrolment is
ended (never deleted or edited otherwise) and a new one is opened in the next year. `student_promotions` has unique
keys on the source and target enrolment, so an enrolment can be progressed only once and a student cannot get two
enrolments in the next year from the same run. Promotion and repeating keep the active student count; graduation ends
the enrolment and frees a place. The subscription engine is untouched.

## Teaching assignments

`Services/Academic/TeachingAssignmentService` (the only writer), `Http/Controllers/School/Academic/TeachingAssignmentController`,
page `teaching-assignments/index`. The Phase 9 assignment routes on the teacher page now use the same service.

- An assignment is a teacher, a class, optionally a stream, and optionally a subject (none: the whole class).
- **Views:** by teacher, by class and by subject, with ended assignments as history (who ended it, when and why).
- **Reassign** ends the old assignment and opens one for the new teacher in one transaction. **End** keeps the row.
- **Conflicts:** an exact duplicate is refused, as is a narrower duplicate of a wider assignment the teacher already
  holds. When Settings → Academic policies → *shared subject teaching* is off (the default), a subject in a class or
  stream can have only one open teacher; when it is on, several may. Each change locks the class row.
- Only active teachers, active classes and streams, and subjects taught in the class can be assigned.
- The teacher's staff record, staff number and internal identity are never changed by this module.

## Student attendance

`Services/Attendance/StudentAttendanceService`, `Services/Attendance/AttendanceSummary`,
`Http/Controllers/School/Attendance/StudentAttendanceController`, models `Attendance/AttendanceSession`,
`Attendance/StudentAttendance`, `Attendance/AttendanceCorrection`, pages `attendance/{index,register,show,student}`.

- A **register** is a class (or one stream of a streamed class) on one date. The unique key
  `(school_class_id, stream_key, session_date)` prevents duplicate registers; a class divided into streams takes one
  register per stream.
- Allowed dates: inside a term of the school's calendar, not in the future, a school day (Settings → Attendance) and
  not a closure day from the calendar (`is_school_closed`). Attendance tracking must be on.
- **Statuses:** Present, Absent, Late, Excused and Sick. The school chooses which of these it uses (Settings →
  Attendance). Bulk marking sets every student to one status at once.
- The students on a register are those whose class assignment covered that date, so a past register is right even
  after a student changed class.
- **Corrections** need `attendance.correct` and a reason (5+ characters). Each correction keeps the old and new status
  in `attendance_corrections`, with who made it and when.
- **Pages:** the list of taken registers (filters: class and a date range; paginated), the register sheet for a class
  or stream and a date (opening an already-taken register shows it instead), a taken register with its corrections,
  and a student's history with a summary per term. The dashboard shows how many of today's registers are taken.
- Teachers see and take only the registers of classes and streams they teach (see teacher scoping).

## Staff attendance

`Services/Attendance/StaffAttendanceService`, `Http/Controllers/School/Attendance/StaffAttendanceController`, model
`Attendance/StaffAttendance`, page `staff-attendance/index`.

- One entry per staff member per day (unique key). The same five statuses, arrival and departure times, and remarks.
- Recording one person or the whole list at once. Later changes are corrections with a reason, kept in
  `attendance_corrections`.
- The list contains staff whose employment had started and who are still employed (active, on leave or suspended).
  Employment status is not changed by attendance, and attendance is not derived from employment status.
- Filters: date and a date range. Each person shows their attendance rate for the range.

## Examinations

`Services/Examinations/{ExaminationService, ExaminationScheduleService, ExaminationRoster}`, controllers
`Examinations/{ExaminationController, ExaminationTypeController, ExaminationPaperController}`, models
`Examinations/{ExaminationType, Examination, AssessmentComponent, ExaminationPaper}`, pages
`examinations/{index,create,edit,types,show}`.

- **Types** (class test, mid-term, end of term and so on) are the school's own. A type in use can only be made
  inactive.
- An **examination** belongs to one term, uses one of the school's grading systems and has weighted **components**
  (for example Class work out of 40, weight 40; Examination out of 100, weight 60). Weights must add up to 100.
- **States:** draft (set-up) → open (marks entry) → published (results released). Components, type, term and grading
  system change only in draft. Going back to draft is allowed while no mark exists. Only an unused draft can be
  deleted.
- **Schedule:** one paper per class (or stream) and subject, with an optional date, time, venue and the teacher who
  enters its marks. Papers can be generated from the class subjects. The service refuses a subject scheduled twice for
  the same students and a class sitting two papers at overlapping times.
- Drafts are visible only to `examinations.manage` holders. Other users see open and published examinations, and only
  the papers they may enter or view.

## Marks entry and calculation

`Services/Examinations/{MarksService, ResultCalculator, GradeResolver}`, `Http/Controllers/School/Examinations/MarksController`,
models `Examinations/{AssessmentMark, AssessmentMarkRevision}`, page `examinations/marks`.

- **Who:** `marks.enter` plus one of: the paper's marks teacher, an open teaching assignment covering the class and
  subject, or `academics.all_classes`.
- **Entry:** the whole sheet is saved at once. Each mark is *scored* (0 to the component maximum), *absent* (counts as
  zero) or *exempt* (the component is left out). A blank leaves a mark as it was; an existing mark cannot be blanked.
- **Submit** hands the paper in. Every student needs a mark for every component.
- **Corrections:** after submission, changes need `marks.correct` and a reason. **Reopen** returns the paper to the
  teacher (also `marks.correct`, with a reason). Nothing can change once results are published.
- **History:** every change to an existing mark is kept in `assessment_mark_revisions` (old and new value, reason,
  who and when). Each mark keeps who entered it and who last changed it.
- **Calculation** (`ResultCalculator`): per component, score ÷ maximum × weight; absent counts as zero; exempt
  components are left out and the remaining weights are scaled up to 100. Any missing mark makes the subject result
  incomplete (no score, no grade). Exact decimal arithmetic (`brick/math`), rounded half up to two decimals.

## Grading integration

The Phase 8 grading systems are used as they are; no scale is built in. Each examination names one of the school's
grading systems. `GradeResolver` maps a final percentage to that system's band: code, description, remark, pass or
fail, and the new optional **grade point** (`grading_bands.grade_point`, editable in Settings → Grading). A score that
no band covers blocks publication with a message naming the score. Nothing assumes a Ghanaian (or any other) scale.

## Results and report cards

`Services/Examinations/{ResultPublicationService, ResultsQuery, ReportCardService, ReportCardDocument}`, controllers
`Examinations/{ResultController, ReportCardController}`, models `Examinations/{ResultPublication, ExaminationResult, ReportCard}`,
pages `examinations/{results,report-cards}`, `report-cards/show`, `results/student`.

- **Before publication** only `results.publish` and `examinations.manage` holders can preview computed results and
  the readiness check (per paper: complete, missing marks, ungraded scores).
- **Publishing** (`results.publish`) stores every subject result with its grade at that moment (total, weighted
  components, grade code, description, remark, points, pass, subject position). Results are complete when every paper
  is submitted and every student has every mark. Incomplete results can be published only when Settings → Academic
  policies → *publish incomplete results* is on, with a reason of 10+ characters, which is kept on the publication.
- **Withdrawing** (with a reason) keeps the publication as history, reopens marks for correction and withdraws the
  report cards. The next publication is a new version.
- **Viewing** published results needs `results.view`; teachers see only their classes and subjects. Views: summary,
  by class (students × subjects, total, average, position when the school shows positions) and by subject. A student's
  results page lists their published results and published report cards.
- **Report cards:** publishing results creates a draft card per student. Class teachers write the class teacher
  remark, subject teachers write subject remarks, and holders of `results.publish` write the head's remark
  (`report_cards.remark` in every case). Publishing cards (`results.publish`, per class or all) freezes everything
  printed on the card (school name and branding, student, results, attendance for the term, remarks, grading key)
  into a snapshot, so later changes never alter a published card. Withdrawn cards are kept with their version; the next
  version carries the earlier remarks over.
- **Printing:** the card page prints from the browser, and `GET /school/report-cards/{card}/pdf` downloads a PDF built
  with the existing `SimplePdf` writer. A draft PDF is marked DRAFT.
- **Visibility:** withdrawn cards are not shown to anyone. A draft card is shown to managers and to remark writers for
  their own classes; a published card to `results.view` holders for their own classes.

## Timetable

`Services/Academic/TimetableService`, `Http/Controllers/School/Academic/TimetableController`, models
`Academic/{TimetablePeriod, TimetableRoom, TimetableEntry}`, pages `timetable/{index,setup,print}`.

- **Set-up** (`timetable.manage`): periods (name, start, end, order; breaks are periods marked as a break) and rooms
  (name, code, capacity, active or inactive).
- **Lessons:** per term, a school day and a period: class (or stream), subject, teacher and room, all optional except
  class and subject. The subject must be taught in the class.
- **Clash prevention before saving:** the lesson dialog calls `POST /school/timetable/lessons/check` while the user
  edits and shows each conflict in words, for example "Kwame Mensah already teaches Basic 2 (Science) on Monday, Period
  1." It checks the class, a stream of it, the teacher and the room. A teacher without a matching teaching assignment
  gives a warning, not an error. The same check runs when saving, under a lock on the term row, and three unique keys
  back it up under concurrent saves.
- **Views:** by class, teacher and room, with the grid of days and periods. Teachers open their own timetable by
  default. A print view hides the navigation. A whole term's timetable can be copied to another term.

## Calendar

`Services/Academic/{CalendarEventService, CalendarFeed}`, `Http/Controllers/School/Academic/CalendarController`, model
`Academic/CalendarEvent`, pages `calendar/{index,create,show,edit}`.

- One calendar per school, read from the sources rather than copied: academic years and terms, examinations (open and
  published, plus drafts for managers) and the school's own events. No item is stored twice.
- **Events** (`calendar.manage`): holiday, school event, academic date, examination, meeting or other, with dates and
  a "school closed" flag. Closure days block attendance registers. The academic year is worked out from the dates on
  the server.
- The dashboard shows the next dates (30 days, at most six items).

## Reports

`Services/Academic/AcademicReports`, `Http/Controllers/School/Academic/AcademicReportController`, page
`academic-reports/index` (`reports.view`).

| Report | Source | Filters |
|---|---|---|
| Student attendance | registers and marks | year, term, class, stream, dates |
| Staff attendance | staff attendance entries | dates |
| Performance | published results | examination, class, subject |
| Promotions | promotion batches and rows | year |
| Teaching load | open teaching assignments, class teacher roles, timetabled lessons per week | term |
| Timetable | lessons, subjects and lessons without a teacher, per class and stream | term |

Each report appears only to users who also hold the permission of its source (for example `staff_attendance.view`).
Class-level reports respect the user's teaching scope. Everything is computed from the school's own records; empty
filters show an empty state, never sample data.

## Routes

`routes/school.php`, in the school route group (`web`, `tenant.school`, `auth`, `account.active`, `school.member`).
Phase 10 adds 70 routes: 69 in the areas below, plus `DELETE /school/settings/academic-years/{year}`.

| Area | Prefix | Permissions |
|---|---|---|
| Calendar | `/school/calendar` | `calendar.view`, `calendar.manage` |
| Teaching assignments | `/school/teaching-assignments` | `teachers.view`, `teaching_assignments.manage` |
| Student attendance | `/school/attendance` | `attendance.view`, `attendance.record` (throttled), `attendance.correct` |
| Staff attendance | `/school/staff-attendance` | `staff_attendance.view`, `.record` (throttled), `.correct` |
| Examinations | `/school/examinations` | `examinations.view`, `examinations.manage`, `marks.correct`, `results.view`, `results.publish` |
| Report cards | `/school/report-cards/{card}` | service check; remarks `report_cards.remark`; PDF throttled |
| Student results | `/school/results/students/{student}` | `results.view` |
| Timetable | `/school/timetable` | `timetable.view`, `timetable.manage` (clash check throttled) |
| Promotions | `/school/promotions` | `students.promote` (apply throttled) |
| Reports | `/school/academic-reports` | `reports.view` |

Records with a public ULID are bound by it in URLs (examinations, papers, report cards, registers, calendar events,
promotion batches, students); set-up records use numeric ids. Both are resolved through the school scope.

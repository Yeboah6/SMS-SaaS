# Academic management (Phase 10)

The school's academic work: academic years and terms, promotion between years, teaching assignments, student and
staff attendance, examinations with weighted marks, results, report cards, the timetable, the school calendar and
academic reports.

Everything runs inside the existing platform. Tenancy (`SchoolContext`, `BelongsToSchool`), authorization (Spatie
permissions with teams), auditing (`AuditLogger`), school settings (`SchoolConfigurationService`), grading scales
(Phase 8 `grading_systems` / `grading_bands`), enrolments (`EnrolmentService`) and the PDF writer (`SimplePdf`) are
reused, not rebuilt. The subscription engine is not touched: promotion and repeating keep the number of active
students unchanged, and graduation ends an enrolment through `EnrolmentService`, which frees a place.

> **Verification status.** Pest feature tests cover the behaviour described here (see [testing.md](testing.md)).
> The React pages pass ESLint and Prettier and the production build succeeds. No browser was available in
> development, so no page was clicked through in a real browser. The Inertia tests check that each page is rendered
> with the right component and data; they do not run the JavaScript.

| Document | Contents |
|---|---|
| [modules.md](modules.md) | Each module: what it does, its rules, and its controllers, services, models, routes and pages |
| [database.md](database.md) | The four migrations: tables, keys, unique indexes and checks |
| [security-and-permissions.md](security-and-permissions.md) | New permissions, default roles, teacher scoping, tenant isolation, audit events |
| [testing.md](testing.md) | Test files, what they cover, and what was not verified |

## Navigation

Each link appears only to holders of its permission:

- **Academics:** Classes, Subjects, Teaching assignments (`teachers.view`), Timetable (`timetable.view`), Calendar
  (`calendar.view`), Promotions (`students.promote`).
- **Attendance:** Class registers (`attendance.view`), Staff attendance (`staff_attendance.view`).
- **Assessment:** Examinations (`examinations.view`), Academic reports (`reports.view`).

Settings has a new **Academic policies** card (`academics` category): shared subject teaching, publishing incomplete
results, the promotion minimum average and attendance, and class and subject positions. Every default is the strict
choice. Academic years are managed where they already were (Settings → Academic years). That page now marks the year
and term whose dates include today, and an unused planned year can be deleted.

The school dashboard replaces its three Phase 9 placeholders with the active year and term (days left), today's
registers (taken, present, absent) and the next dates from the calendar.

## Out of scope

Phase 10 adds none of the following: school fees, expenses, books, the parent portal, the student portal, a full
teacher portal, SMS delivery or advanced billing. Teachers use the school workspace with their permissions narrowed to
their own classes and subjects. Nothing is sent to parents when attendance is taken or results are published.

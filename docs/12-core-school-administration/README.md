# Core school administration (Phase 9)

The school's own records: students and their admissions and enrolments, parents and guardians, teachers and other
staff, classes with streams, and subjects. Includes notes, private documents, search, CSV/Excel import and export,
and the link between enrolment and the Phase 6 student capacity.

Everything runs inside the existing platform. Tenancy (`SchoolContext`, `BelongsToSchool`), authorization (Spatie
permissions with teams), auditing (`AuditLogger`), notifications, invitations (`InvitationService`), private storage
(`SchoolStorage`) and the subscription engine (`CapacityService`) are reused, not rebuilt.

> **Verification status.** Pest feature tests cover the behaviour described here (see [testing.md](testing.md)). The React pages pass ESLint and the production build succeeds. No browser was available in development, so no page
> was clicked through in a real browser. No email was delivered: the mail driver is `log` in development and the
> notification fake in tests. Internal staff identities are identifiers only; no mailbox exists for them.

| Document | Contents |
|---|---|
| [architecture.md](architecture.md) | Tables, services, controllers, routes and pages, and how they connect to earlier phases |
| [capacity.md](capacity.md) | **Exactly which students count against capacity, where it is enforced, and the locking** |
| [students-and-enrolments.md](students-and-enrolments.md) | Student records, statuses and transitions, admission numbers, enrolments, class history |
| [parents-and-guardians.md](parents-and-guardians.md) | Guardian records, links and flags, relationship types, duplicates, accounts |
| [staff-and-identities.md](staff-and-identities.md) | Teachers and staff, employment, internal identities, invitations, teaching assignments |
| [classes-and-subjects.md](classes-and-subjects.md) | Classes, streams, subjects and the rules for deleting them |
| [notes-and-documents.md](notes-and-documents.md) | Student notes (visibility, revisions) and private documents and photos |
| [import-export.md](import-export.md) | The student import (template, validation, preview, confirmation) and exports |
| [security-and-permissions.md](security-and-permissions.md) | Permissions, default roles, tenant isolation, sensitive data and audit events |
| [environment.md](environment.md) | Configuration values and settings |
| [testing.md](testing.md) | Test files, what they cover, and what was not verified |

## Navigation

The school sidebar has two new sections. Each link appears only to holders of its permission:

- **People:** Students (`students.view`), Admissions (`students.admit`), Parents/Guardians (`parents.view`), Teachers
  (`teachers.view`), Staff (`staff.view`).
- **Academics:** Classes (`classes.view`), Subjects (`subjects.view`).

Settings has a new **People** card: admission and staff number formats, manual admission numbers, the identity
namespace and extra relationship types.

## Out of scope

Phase 9 adds none of the following: attendance, promotion or progression, examinations, assessments, marks,
results, timetables, school fees, invoices to parents, payment collection, expenses, a library, portals (student,
parent or teacher), SMS delivery, storage add-ons or analytics. Parent and student records have a reserved `user_id`
for the later portals, but no accounts are created for them and nothing is linked automatically.

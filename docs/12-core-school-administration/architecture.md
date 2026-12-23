# Architecture

## Tables

Three migrations, all additive. Every table carries `school_id`. Child tables reference their parent through a
composite foreign key `(parent_id, school_id) → (id, school_id)`, so a row can never point at another school's
record. No foreign key cascades deletion: student, staff, enrolment and academic history is restricted
(`restrictOnDelete`), and user references are set to null when a user is removed.

| Migration | Tables |
|---|---|
| `2026_12_26_000001_create_staff_tables` | `school_sequences`, `staff_members`, `staff_identities` |
| `2026_12_26_000002_create_class_and_subject_tables` | `school_classes`, `class_streams`, `subjects`, `class_subject`, `teaching_assignments` |
| `2026_12_26_000003_create_student_tables` | `students`, `guardians`, `guardian_student`, `student_enrolments`, `student_class_assignments`, `student_notes`, `student_note_revisions`, `school_documents`, `data_imports`, `data_import_rows` |

"At most one" rules are enforced by unique indexes on virtual columns:

| Rule | Virtual column |
|---|---|
| One active enrolment per student | `student_enrolments.active_student_id` = `IF(status = 'active', student_id, NULL)` |
| One open class assignment per enrolment | `student_class_assignments.current_enrolment_id` = `IF(effective_to IS NULL, student_enrolment_id, NULL)` |
| One primary guardian per student | `guardian_student.primary_student_id` = `IF(is_primary = 1, student_id, NULL)` |
| One assignment per teacher, class and subject | `teaching_assignments.subject_key` = `IFNULL(subject_id, 0)` |

Other unique keys: admission number and staff number per school; class name and code per school; stream name per
class; subject name and code per school; `staff_identities.identity` and `staff_members.internal_identity` across
the **whole platform**.

Records that people see in URLs have a ULID `public_id` (students, guardians, staff, classes, subjects, enrolments,
notes, documents, imports). Internal ids appear only in form options (class, stream and year selectors), and they are
always resolved through the school-scoped models.

## Services

| Service | Responsibility |
|---|---|
| `Students\EnrolmentService` | The only writer of enrolments: admission, re-enrolment, class changes, ending enrolments; the school lock and capacity check |
| `Students\ActiveStudentCounter` | The Phase 6 `ActiveEnrolmentCounter` implementation (see [capacity.md](capacity.md)) |
| `Students\StudentService` | Create (optionally admitting), update, delete; admission numbers; sensitive fields |
| `Students\StudentStatusService` | Status transitions |
| `Students\StudentNoteService` | Notes, visibility, revisions, attachments |
| `Students\StudentImportService` | Import preview and confirmation |
| `Students\StudentDirectory` | Server-side search and filters; exports |
| `People\GuardianService` | Guardians, duplicates, links and flags |
| `People\StaffService` | Teachers and staff, employment status, invitations, teaching assignments |
| `People\StaffIdentityService` | Internal identities: generation, regeneration, retirement |
| `People\NumberingService` + `SequenceGenerator` | Admission and staff numbers from locked per-school sequences |
| `People\PeopleSettings` | Number formats, manual numbers, identity namespace, relationship types (`school_settings`, category `people`) |
| `People\SchoolDocumentService` | Private documents |
| `People\ProfilePhotoService` | Profile photos |
| `Academic\ClassService`, `Academic\SubjectService` | Classes, streams, class subjects; subjects |
| `Support\Spreadsheet\SpreadsheetReader` / `SpreadsheetWriter` | CSV and minimal XLSX reading and writing, with no extra dependency |

Services check permissions themselves (`AuthorizesActions`), in addition to the route middleware, so a service
called from anywhere enforces the same rules.

## Connections to earlier phases

- **Phase 6 capacity:** `ActiveStudentCounter` replaces `NullActiveEnrolmentCounter`, which is deleted. Admissions call
  `CapacityService::assertCanEnrol` under the school lock and `checkThresholds` afterwards.
- **Phase 4 invitations:** `InvitationService::create()` takes optional `details` lines, shown in the invitation email.
  Staff invitations use them to explain the internal identity. A new `InvitationAccepted` event is dispatched on
  acceptance; `LinkStaffAccount` listens and links the staff record that sent the invitation.
- **Memberships:** suspending an account from a staff record uses `SchoolMembershipService::suspend`.
- **Audit and notifications:** `AuditLogger` (school audit log) and Laravel notifications (`StaffIdentityChanged`, mail
  and database channels).
- **Storage:** `SchoolStorage` (private disk, `schools/{id}/…`, `assertOwned`).
- **Academic years (Phase 8):** enrolments belong to an academic year; closed years accept no new enrolments.

## Controllers and routes

All under the school host (`/school/...`), behind `tenant.school`, `auth`, `account.active` and `school.member`,
with a `can:` middleware per route and throttling on writes.

| Controller | Routes |
|---|---|
| `School\People\StudentController` | `/students` list, create, show, edit, delete, export, photo |
| `School\People\AdmissionController` | `/admissions`; `/students/{id}/enrol`, `/class`, `/status` |
| `School\People\StudentRecordController` | `/students/{id}/notes`, `/documents`, `/guardians` |
| `School\People\StudentImportController` | `/students/imports` (template, upload, preview, confirm, cancel, failed rows) |
| `School\People\GuardianController` | `/parents` (and `/parents/lookup` for linking) |
| `School\People\StaffController` | `/teachers` and `/staff` (same controller; the route fixes the category) |
| `School\Academic\ClassController` | `/classes` (and streams, class subjects) |
| `School\Academic\SubjectController` | `/subjects` |
| `School\Settings\PeopleSettingsController` | `/settings/people` |

A teacher's record opened under `/staff/…`, or a staff record under `/teachers/…`, is not found.

## Pages

React pages under `resources/js/pages/school/`: `students/{index,create,edit,show}`,
`students/imports/{index,show}`, `admissions/index`, `parents/{index,create,edit,show}`,
`staff/{index,create,edit,show}` (shared by teachers and staff), `classes/{index,create,edit,show}`,
`subjects/{index,create,edit,show}`, `settings/people`. Shared components are in `resources/js/components/people/`.
They use the existing design system (page header, filters, tables, dialogs, badges, form fields); no new
dependency was added.

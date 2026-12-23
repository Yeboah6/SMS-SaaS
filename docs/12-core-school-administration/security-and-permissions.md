# Security, permissions and audit

## Permissions

Added to the `Permission` catalogue and granted to the default roles by `php artisan access:sync`. Existing schools
receive the new defaults; permissions a school removed from a role are not added back.

| Group | Permissions |
|---|---|
| Students | `students.view`, `create`, `update`, `delete`, `export`, `admit`, `manage_enrolments`, `change_status`, `import`, `manage_notes`, `view_restricted_notes`, `manage_documents`, `view_sensitive` |
| Parents | `parents.view`, `create`, `update`, `delete`, `manage_relationships` |
| Teachers | `teachers.view`, `create`, `update`, `delete`, `manage_identity` |
| Staff | `staff.view`, `create`, `update`, `delete`, `manage_documents` |
| Classes | `classes.view`, `create`, `update`, `delete` |
| Subjects | `subjects.view`, `create`, `update`, `delete` |

Default roles:

| Role | Phase 9 permissions |
|---|---|
| Proprietor, Headteacher | All |
| School Administrator | All except `students.view_restricted_notes` |
| Assistant Headteacher | View students, parents, teachers, staff, classes, subjects; update students, change status, manage notes, restricted notes, sensitive data |
| Admissions Officer | View, create, update and admit students, manage enrolments, import, manage documents; view, create and update parents and manage relationships; view classes and subjects |
| Teacher, Class Teacher | View students, manage notes, view classes and subjects |
| Subject Teacher, Examination Officer | View students, classes and subjects |
| Accountant | View students, parents and classes |

Every route has a `can:` middleware, and every service checks the permission again, so the rule holds however a
service is called.

## Tenant isolation

- Every Phase 9 model uses `BelongsToSchool`: queries are scoped to the current school (fail-closed when there is
  none), and `school_id` is set by the server on create. It is not fillable, so a `school_id` sent by the browser is
  ignored.
- Route parameters are resolved through the scoped models (public ULIDs for people, classes and subjects). Another
  school's record, or a record reached through another person's URL (a note, a document or a stream of a different
  student or class), is **not found**. Changing ids in a URL changes nothing.
- Ids in form data (academic year, class, stream, subject, class teacher, guardian) are looked up within the school
  and refused if not found there.
- Composite foreign keys `(id, school_id)` make cross-school references impossible in the database itself.
- All pages need a signed-in, active member of the school. There are no public routes to personal records.

## Sensitive data

| Data | Protection |
|---|---|
| Medical information, support needs | Encrypted at rest; shown, saved and exported only with `students.view_sensitive` (never exported at all) |
| Medical documents | Listed and downloadable only with `students.view_sensitive` |
| Date of birth, contact details, guardians in exports | Only with `students.view_sensitive` |
| Note bodies and revisions | Encrypted at rest; visibility rules; never in the audit log |
| Import rows | Encrypted at rest |
| Documents and photos | Private disk, school folder, random names, authorised download only |

Passwords, invitation tokens, document contents and note bodies are never logged. No temporary credentials are
created: staff get access only by accepting an invitation and setting their own password.

## Audit events

School audit log (`school_audit_logs`), with the acting user:

| Area | Events |
|---|---|
| Students | `students.created`, `updated` (field names only), `deleted`, `admitted`, `re_enrolled`, `class_changed`, `status_changed`, `photo_updated`, `exported` |
| Imports | `students.import_previewed`, `import_failed`, `import_cancelled`, `import_completed` |
| Notes | `students.note_created`, `note_updated`, `note_deleted` (id, category and visibility only) |
| Documents | `documents.uploaded`, `downloaded`, `deleted` |
| Parents | `parents.created`, `updated`, `deleted`, `linked`, `link_updated`, `unlinked` |
| Teachers and staff | `teachers.created` / `staff.created`, `updated`, `deleted`, `staff.employment_status_changed`, `staff.invited`, `staff.account_linked`, `staff.identity_assigned`, `staff.identity_regenerated`, `staff.photo_updated`, `teachers.assignment_added`, `teachers.assignment_removed` |
| Classes and subjects | `classes.created`, `updated`, `deleted`, `stream_created`, `stream_updated`, `stream_deleted`, `subjects_updated`; `subjects.created`, `updated`, `deleted` |
| Settings | `school.settings.people_updated` (field names) |

## Notifications

- Staff invitations: the existing `SchoolInvitationNotification` (mail), with lines explaining the internal identity.
- Identity regenerated: `StaffIdentityChanged` (mail and database) to the linked account, if any.
- Capacity warning and capacity reached: the existing Phase 6 subscription notices.

No SMS is sent. Mail goes through the configured transport. It is `log` in development, so nothing was delivered.

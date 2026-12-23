# Student notes, documents and photos

## Notes

A note on a student's record has a title, a body, a category (general, academic, behaviour, parent communication,
administrative, welfare, other), a visibility, an optional follow-up date and an optional attachment.

| Visibility | Who can read it |
|---|---|
| General | Anyone who can view the student (`students.view`) |
| Academic | Staff who manage student notes (`students.manage_notes`) |
| Restricted | Holders of `students.view_restricted_notes` only (Proprietor and Headteacher by default) |

- Only notes the viewer may read are sent to the page. A note the user may not read is "not found", even by its id.
- Writing needs `students.manage_notes`, and a note can only be given a visibility the author can read.
- A note can be edited or deleted by its author, or by a holder of `students.view_restricted_notes`.
- Each edit saves the previous title, body, category and visibility as a **revision** (`student_note_revisions`), with
  who edited it.
- Deletion is soft and records who deleted it.
- Note bodies (and revision bodies) are encrypted at rest.
- The audit log records only the note's id, category and visibility (`students.note_created`, `note_updated`,
  `note_deleted`). The title and body are never logged.

## Documents

Students and staff can have private documents (`school_documents`):

- **Students:** birth certificate, admission, previous school record, academic, identification, medical, other.
- **Staff:** employment, qualification, certification, identification, other.

| Rule | Detail |
|---|---|
| Storage | The private disk (`tenancy.storage.disk`, never public), under `schools/{school id}/students/{student id}/documents/` or `…/staff/{staff id}/documents/` |
| File names | Random (ULID); the original name is kept only as a label |
| Validation | Type from the list above; file types pdf, jpg, jpeg, png, webp, doc, docx (checked by content, not only the extension); at most `PEOPLE_DOCUMENT_MAX_KB` (5 MB) |
| Integrity | Size and SHA-256 are recorded |
| Download | Only through `/school/students/{id}/documents/{document}` (or the staff equivalent), which checks the permission, that the document belongs to **that** person, and that the stored path is inside the school's folder. Another person's URL gives 404 |
| Medical documents | Listed and downloadable only for holders of `students.view_sensitive`, like the medical details; 404 for anyone else |
| Upload and delete | `students.manage_documents` / `staff.manage_documents` |
| Deletion | Soft. The file is kept, and the record stays in the audit trail |
| Audit | `documents.uploaded`, `documents.downloaded`, `documents.deleted`: owner, type, title, size and checksum, never the contents |

The storage path is never sent to the browser.

## Profile photos

Students and staff can have a photo (jpg, png or webp, at most `PEOPLE_PHOTO_MAX_KB`, 2 MB), stored on the private
disk in the school's folder and served only through an authenticated route (`…/photo`). Replacing a photo deletes
the old file. Audited as `students.photo_updated` / `staff.photo_updated`.

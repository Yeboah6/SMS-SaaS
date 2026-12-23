# Students, admissions and enrolments

## The student record

`students` holds the person: names, gender, date of birth, contact details, address, previous school, admission
source, photo and two **sensitive** fields, `medical_information` and `support_needs`. Both are encrypted at rest and
readable or writable only by holders of `students.view_sensitive`. For anyone else they are dropped on save and
`null` in the page props.

The record does not hold the class. Placement lives in enrolments, so a student's history survives class changes,
re-enrolment and new academic years.

## Statuses

| Status | Meaning | Counts against capacity |
|---|---|---|
| `applicant` | Applied, not admitted; no enrolment | No |
| `active` | Enrolled | Yes |
| `suspended` | Temporarily suspended; keeps the enrolment and the place | Yes |
| `transferred`, `withdrawn`, `graduated`, `inactive` | Left; the enrolment is ended and kept | No |

Allowed changes through `StudentStatusService` (`POST /school/students/{id}/status`, permission
`students.change_status`, reason required):

| From | To |
|---|---|
| applicant | withdrawn, inactive |
| active | suspended, transferred, withdrawn, graduated, inactive |
| suspended | active, transferred, withdrawn, inactive |
| transferred, withdrawn, graduated, inactive | — (re-enrol instead) |

`applicant → active` is admission and `left → active` is re-enrolment: both go through `EnrolmentService` because
they create an enrolment and need a capacity check. A leaving status ends the active enrolment with the matching
enrolment status (`transferred`, `withdrawn`, `completed` for graduated, `ended` for inactive), the effective date and
the reason. Each change is audited as `students.status_changed`, with from, to, date and reason.

## Admission numbers

Numbers are generated on the server from a per-school sequence (`school_sequences`, row-locked), in the school's
format from Settings → People:

| Setting | Default | Example |
|---|---|---|
| Prefix | `ADM` | |
| Include the academic year | yes (the year the admission year starts in) | `ADM/2026/0001` |
| Digits | 4 | |
| Separator | `/` (or `-`) | `BFA-00001` with prefix BFA, no year, 5 digits |

With the year included there is a separate sequence per year. The generator skips any number already used,
including by a soft-deleted record or one typed by hand. A unique index `(school_id, admission_number)` is the last
guard.

**Typed numbers.** A number sent by the browser is ignored unless the school has turned on *Allow manual admission
numbers*. Then it is upper-cased and validated (letters, digits, `/` and `-`, at most 40 characters), and refused if
it is used anywhere in the school, including by deleted records. Admission numbers are unique per school, not
across schools.

## Admission and enrolment

An enrolment (`student_enrolments`) places a student in an academic year, a class and optionally a stream:

- Admission: `StudentService::create` with "Admit now" (needs `students.create` and `students.admit`), or
  `POST /school/students/{id}/enrol` for an applicant (needs `students.admit`).
- Re-enrolment of a student who left: the same route (needs `students.manage_enrolments`). It creates a **new**
  enrolment; the earlier ones stay.

Checks, in this order, under the school lock:

1. The student is not already enrolled (`active` or `suspended`).
2. The academic year, class and stream belong to the school (they are looked up through the school-scoped models,
   so another school's ids are simply not found); the year is not closed; the class and stream are active; a class
   that has active streams needs one of its own streams.
3. The enrolment date is not in the future and not after the end of the academic year.
4. Subscription capacity ([capacity.md](capacity.md)), then the class's and stream's own capacity, if set.

Admission sets the student to `active` and fills the admission date and admission year if they are empty. It is
audited as `students.admitted` (or `students.re_enrolled`) with the class, year and date.

## Class and stream changes

`POST /school/students/{id}/class` (needs `students.manage_enrolments`, reason required) moves the active enrolment
to another class or stream. The current `student_class_assignments` row is closed (`effective_to`) and a new one
opened, so the full placement history is kept. The enrolment itself, and therefore the capacity count, does not
change. A change cannot take effect before the current assignment started. Audited as `students.class_changed`.

## Deleting

Only an applicant who was never enrolled can be deleted, with a reason. Deletion is soft, and the admission number
stays reserved. Anyone with enrolment history is kept; change their status instead.

## Search, filters and pagination

`StudentDirectory::query()` runs on the server: search by admission number, first, middle or last name, full name or
phone (LIKE wildcards in the search text are escaped), and filters by status, class, stream, gender and academic
year. The list is paginated (`people.per_page`, 25). Filter values are validated; unknown values are refused.

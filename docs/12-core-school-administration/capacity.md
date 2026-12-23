# Student capacity (Phase 6 integration)

Phase 6 built the capacity engine (`CapacityService`, `EntitlementService`) but had nothing to count. It counted
through the `ActiveEnrolmentCounter` contract, bound to a placeholder (`NullActiveEnrolmentCounter`) that reported "count
unavailable". Phase 9 replaces the placeholder with a real counter and makes every admission go through a
capacity check. No second capacity system was created.

## What counts

`App\Services\Students\ActiveStudentCounter` (bound in `AppServiceProvider`) counts a student when all of the
following hold:

1. The student has an enrolment (`student_enrolments`) with status `active`. A student has at most one: the unique
   index on the virtual column `active_student_id` enforces it in the database.
2. The student record's status is `active` or `suspended`. **A suspended student keeps their place.**
3. The student record is not soft deleted.
4. The enrolment and the student both belong to the school being counted (explicit `school_id` on both tables).

The count is a single SQL `COUNT(*)` over `student_enrolments` joined to `students`, run on the server every time.
The browser never sends a count, and none is cached.

| Student | Counts? |
|---|---|
| Applicant (never enrolled) | No |
| Active | Yes |
| Suspended | Yes |
| Transferred, withdrawn, graduated, inactive (enrolment ended) | No |
| Soft-deleted record | No |
| Moved to another class or stream | Yes, once (the same enrolment) |
| Student of another school | Never |
| Staff and teachers | Never (every plan includes unlimited staff) |

**Permitted capacity** is unchanged from Phase 6: plan base capacity (or the negotiated Enterprise capacity in
`student_capacity_override`) plus purchased 50-place blocks. A school with no subscription that grants access has
no permitted capacity, so it can enrol no one.

## Where it is enforced

Every way a student starts counting goes through `EnrolmentService`, the only writer of enrolments:

| Action | Entry point | Check |
|---|---|---|
| Admit on creation (student form with "Admit now") | `StudentService::create` with a placement | 1 place |
| Admit an applicant | `EnrolmentService::enrol` (`POST /school/students/{id}/enrol`) | 1 place |
| Re-enrol a student who left | `EnrolmentService::enrol` | 1 place |
| Import with enrolment | `StudentImportService::confirm` | **all valid rows at once** |

Status changes cannot make a student count without going through enrolment: `StudentStatusService` refuses
`applicant → active` and `left → active` and points to admission or re-enrolment instead. `suspended → active` is
allowed because the student's enrolment (and place) was never released.

## Concurrency: the school row lock

`EnrolmentService::underSchoolLock()` opens a transaction whose **first statement** is
`SELECT … FROM schools WHERE id = ? FOR UPDATE`. Inside that lock the service counts the active students, compares
with the permitted capacity, and writes the enrolment. The capacity notices (`checkThresholds`) run after the
commit.

Why the lock must come first: InnoDB's repeatable-read snapshot is taken at the first plain read of a transaction.
Taking the lock first means the count sees every enrolment committed before the lock was granted. Two requests
competing for the last place are serialised: the second waits, then counts the first one's enrolment, and is
refused. A test asserts that the lock query runs before the count query.

The locks are always taken in the same order (school → numbering sequence → student), so admissions cannot deadlock
each other.

## Imports

When an import enrols students, capacity is checked for **all** valid rows together, under the school lock, before
any row is written. If the school has room for 3 and the file has 4 valid rows, nothing is imported and the message
says how many places are left. A capacity error never leaves an import half done. (A row can still fail on its own,
for example because its class became inactive since the preview; it is then recorded as a failed row.)

## What frees a place

Only ending the active enrolment: a status change to transferred, withdrawn, graduated or inactive. The enrolment is
closed (status `transferred`, `withdrawn`, `completed` or `ended`, with `ended_on`, the reason and who ended it) and
kept as history.

- **Historical enrolments are never deleted to free places.**
- Closing an academic year does not end enrolments and does not free places. (Promotion and progression are a
  later phase.)
- Deleting is possible only for an applicant who was never enrolled, so a deletion never frees a place either.

## Messages

| Situation | Message (validation error on `capacity`) |
|---|---|
| At capacity | "The school has reached its permitted capacity of N active students. Purchase additional capacity or upgrade the plan in Subscription." |
| Import larger than the room left | "Only X of the Y students can be enrolled: the school's permitted capacity is N active students and A are enrolled. …" |
| No subscription granting access | "Students cannot be enrolled because the school does not have an active subscription. Renew or choose a plan in Subscription." |

The Students list, the Admissions page and the import preview show the capacity summary from
`CapacityService::summary()`. That display is for information only and is never used for enforcement.

## Notices

After each admission, re-enrolment or import, `CapacityService::checkThresholds()` runs. It is the existing Phase 6
mechanism: it records `capacity_warning` / `capacity_reached` subscription events once per capacity level and
notifies the school through `SubscriptionNotifier`.

## Class and stream capacity

A class or stream may have its own optional `capacity` (room size). This is separate from the subscription capacity
and is checked as well: "Basic 1 is full (30 students)." A class's capacity cannot be set below its current number
of active students.

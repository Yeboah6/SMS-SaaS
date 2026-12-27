# Security and performance

## Tenant isolation

- School reports run in the school context. Eloquent queries are filtered by the `SchoolScope` global scope; every
  raw `DB::table` query in the report services names `school_id` on its main table (reviewed for each query).
- **Filter ids are validated before any report runs**: years, terms, classes, streams, subjects and examinations must
  exist in the current school (`Rule::exists(...)->where('school_id', …)`), so an id from another school is a 422, not
  an empty or foreign report. A teacher's class filter must be one of their classes.
- The school id is never taken from the request: it comes from the address (Phase 3 tenancy).
- `PlatformAnalytics` aborts unless the platform context is set; platform analytics read platform tables (and counts
  per school) and never switch into a school.
- The activity log of a school is read through `SchoolAuditLog` (tenant-scoped); a person id from another school is
  refused.

## Sensitive data

- No passwords, tokens, provider secrets, SMS or e-mail contents are shown or exported (see [audit.md](audit.md)).
- Staff reports show no contact details, salaries, identity numbers, emergency contacts, documents or notes.
- SMS failure reports mask the phone number; delivery logs show at most 120 characters of the provider's error.
- Platform usage reports are counts only; no student, staff, guardian or file detail.
- Revenue is shown only with `platform.billing.view`; school finance only with `finance.reports.view`.
- Exports are audited, throttled, limited in size, never stored, and sent with `Cache-Control: no-store`.

## Query design

- Aggregations are done in SQL (`GROUP BY`, `SUM`, `COUNT`, `CASE`) with indexes on `school_id` and the date or status
  column filtered; rows are not loaded to be counted in PHP.
- Eager loading only of the columns shown (`with('relation:id,name')`); models are strict (lazy loading throws), so an
  N+1 query cannot slip in unnoticed.
- Multi-school figures use one grouped query per source (`ActiveStudentCounter::activeCountsBySchool()`,
  `EntitlementService::fromSubscriptions()` with one add-on query for all subscriptions), not one query per school.
- Tests check that the number of queries does not grow with the number of students, staff or schools.
- Long lists are paginated on screen (`reports.per_page`, 50); exports read every row up to the export limit.
- Filters are validated (types, dates, `to` not before `from`, choices from fixed lists), and pages are capped.

## Index

One index was added (see [database.md](database.md)): `school_audit_logs (school_id, user_id, created_at)` for the
person filter and the staff activity report. The other report queries are served by existing indexes (school id with
status or date columns on enrolments, attendance sessions, results, fee payments, stock movements, SMS tables,
payments by status and date).

## Caching

Reports are **not cached**. Each is a handful of grouped queries on indexed columns, and figures change as records
are saved (a payment, a register, a refund): a cache would show stale or, if keyed wrongly, another user's figures.
If caching is needed later, the key must include the school, the report, the validated filters and the user's scope
(school-wide or their class ids), and the entry must be cleared when the underlying records change.

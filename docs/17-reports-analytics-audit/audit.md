# Audit

Phase 14 does **not** add an audit system. It reads the two existing tables written by `AuditLogger` since Phase 3:
`school_audit_logs` (school context) and `platform_audit_logs` (platform context).

## What each entry records

| Field | Source |
|---|---|
| Who | `user_id` (the signed-in user or the given actor); "System" when empty (scheduled jobs, webhooks) |
| Where | `school_id` (school log) or the school concerned (platform log) |
| What | `action` (e.g. `finance.payment.recorded`), shown with a readable label |
| Which record | `auditable_type` and `auditable_id`, shown as e.g. "Fee payment #12" |
| When | `created_at` |
| Details | `metadata`: before/after values, reasons, references, counts, as each feature recorded them |
| Address | `ip_address` |
| Browser (new) | `user_agent` (first 255 characters), shown as e.g. "Firefox on Windows" |

Before/after values and reasons are whatever each feature already records (for example reversals and refunds carry
the reason, setting changes carry old and new values); Phase 14 did not change what features record, apart from the
new events below.

## New events

| Action | When |
|---|---|
| `auth.login` | A school member signs in at their school's address (school log). Platform sign-ins keep `platform.login`. |
| `reports.exported` | A school report (workspace, finance or inventory) is exported: report key, format, row count and filters. **No figures.** |
| `audit.exported` | The school activity log is exported: format, row count, filters |
| `platform.analytics.exported` | A platform analytics report is exported: report key, format, row count, filters |
| `platform.activity.exported` | The platform activity log is exported: format, row count, filters |

Viewing a report is not recorded (it changes nothing and would flood the log).

## Entries cannot be changed or deleted

Audit entries are append-only. Each protection below is covered by `tests/Feature/Audit/AuditProtectionTest.php`:

| Path | Protection |
|---|---|
| One entry through the model (`save`, `update`, `delete`, `increment`, `destroy`) | `SchoolAuditLog` and `PlatformAuditLog` throw a `LogicException` on their `updating` and `deleting` events (Phase 14). `update([...])` is refused even earlier, because no attribute can be mass-assigned. |
| Bulk queries that skip model events (`update`, `delete`, `forceDelete`, `truncate`, `increment`/`decrement` and their `Each` forms, `upsert`, `touch`, `updateOrInsert`, `updateFrom`) | **Phase 14.1:** both models use `AppendOnlyBuilder`, which throws a `LogicException` before any SQL is sent. Inserting and reading work as before. |
| Raw `DB::table()` queries | These bypass the models, so the test scans the application code (`app/`, `routes/`, `config/`, `database/seeders/`) and fails if any statement writes to an audit table or audit model outside `AuditLogger`, or contains raw SQL that changes one. Today the only raw queries on these tables are counts in `PlatformAnalytics` and `StaffReports`. |
| Routes | No route changes or removes an entry. Every `audit`/`activity` route accepts only `GET`/`HEAD`, and `PUT`, `PATCH`, `POST` and `DELETE` on an entry's URL return 404/405, on the platform and in a school. |
| Database links | `school_audit_logs.school_id` is `RESTRICT`, so a school with entries cannot be removed from under its log (and the application only soft-deletes schools). `user_id` on both tables, and `platform_audit_logs.school_id`, are `SET NULL`: if a row were ever hard-deleted from the database, the entry stays and only loses the link. No application code hard-deletes users or schools. |

The existing tables and `AuditLogger` are unchanged. No second audit system was added, and no historical entry was
altered.

## What is never shown

`AuditLogger` already removes secrets when writing. In addition, `AuditPresenter` hides, when showing or exporting:

- any detail whose key contains `password`, `token`, `secret`, `hash`, `authorization`, `credential` or `api_key`;
- keys that can hold the text of a message or document: `body`, `content`, `text`, `message_text`, `html`;
- long values are shortened (160 characters).

Administrative notes and reasons stay visible (they are why the entry matters). SMS and e-mail contents are never
written to the audit log by the messaging features.

## The two log pages

| | School: `/school/audit` | Platform: `/platform/activity` |
|---|---|---|
| Permission | `audit.view`; export `audit.export` | `platform.activity.view`; export `platform.activity.export` |
| Covers | The current school only (tenant scope; another school's person id is refused) | Platform actions, with the school concerned |
| Filters | Search (action, person), category, person, from/to | Search (action, person, school), category, person, school, from/to |
| Categories | Sign-in and access, people, academic structure, attendance, assessment, school finance\*, inventory\*, communication and SMS, school set-up, subscription\*, reports and downloads | Schools, subscriptions, billing, SMS, school fees, settings, users and roles, super admins, exports and more |
| Paging | 30 per page | 25 per page |

\* Only for users who also hold `finance.reports.view`, `inventory.reports.view` or `subscription.view`; the entries are
left out of the query (not just hidden on screen), so search and export cannot reveal them either.

## Coverage

The 204 action names recorded across the application before Phase 14 fall into these categories; the categories are
matched by action prefix (`SchoolAuditTrail::CATEGORIES`, `PlatformActivityService::CATEGORIES`). Entries whose
action matches no category are still listed (category "Other") and can be found by search.

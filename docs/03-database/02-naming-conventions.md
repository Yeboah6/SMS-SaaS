# 02 — Database naming conventions

| Topic | Convention |
|---|---|
| Tables | plural `snake_case` (`student_enrollments`) |
| Columns | singular `snake_case`; boolean columns start with `is_`/`has_`; date columns end `_on` (date) or `_at` (timestamp) |
| Primary key | `id`, unsigned `BIGINT` auto-increment |
| Public identifier | `public_id` `CHAR(26)` ULID, unique, on externally exposed records. Route binding uses it. |
| Foreign keys | `<singular_table>_id` (`school_id`, `academic_year_id`); a role prefix when ambiguous (`from_enrollment_id`, `assigned_to`, `head_staff_id`) |
| Tenant column | `school_id` on every school-owned table |
| Timestamps | `created_at`, `updated_at` on every table except pure append-only framework tables |
| Soft deletes | `deleted_at` only for records that people delete but history must survive (`schools`, `students`, `parents`, `staff`, `student_notes`, `books`, `announcements`, `stored_files`). Not used on financial or academic-history tables. |
| Constraint names | Laravel defaults (`<table>_<columns>_unique`, `_foreign`, `_index`); explicit names only for CHECK constraints (`academic_years_dates_check`) |
| Indexes | Foreign keys (automatic in MySQL), `school_id`-led composites for the main list queries, status + date for filters and reports, unique business identifiers |
| Status columns | `VARCHAR` holding a PHP backed enum value. Enums live in `app/Enums`. No free-text statuses. |
| Money | `DECIMAL(14,2)` plus `currency CHAR(3)` |
| Text | `VARCHAR` for names and codes, `TEXT` for free text, `JSON` only for genuinely structured data (webhook payloads, audit changes) |
| Cascade rules | `RESTRICT` by default; `CASCADE` only for configuration that is meaningless without its parent (domains, profile, settings, pivots); `SET NULL` for optional references to users |
| Reserved words | Avoid MySQL reserved words as column names (`key`, `group`, `value`): use `setting_key`, `category`, `setting_value` |
| Enforced rules via generated columns | "At most one X per school" is enforced by a unique index on a virtual column (`primary_school_id`, `active_school_id`) |

## Models

`app/Models/Platform` holds school and platform models, `app/Models/Academic` holds calendar models. Models use PHP attributes (`#[Fillable]`),
`casts()` methods, backed-enum casts and typed relationships. Factories mirror the model namespaces under `database/factories`.

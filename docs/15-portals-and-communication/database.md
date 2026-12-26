# Database changes (Phase 12)

Two migrations, both additive. No existing column, table or row is altered except the one-off backfill of
`notifications.school_id` described below. Both roll back cleanly (`php artisan migrate:rollback --step=2`); this was
run against the test database and the migrations were then re-applied.

## `2027_01_01_000001_add_portal_links_and_notification_school`

### `school_invitations` (new columns)

| Column | Type | Meaning |
|---|---|---|
| `purpose` | string(20), default `membership` | `membership` (unchanged behaviour), `guardian_portal` or `student_portal` (`App\Enums\InvitationPurpose`) |
| `guardian_id` | nullable bigint | The guardian record a parent-portal invitation links on acceptance |
| `student_id` | nullable bigint | The student record a student-portal invitation links on acceptance |

Composite foreign keys `(guardian_id, school_id) → guardians(id, school_id)` and `(student_id, school_id) →
students(id, school_id)`, `restrictOnDelete`. An invitation can only point to a record of its own school, and a record
with an invitation history cannot be hard-deleted.

### `notifications` (new column)

| Column | Type | Meaning |
|---|---|---|
| `school_id` | nullable FK `schools`, `nullOnDelete` | The school a notice belongs to. `null` for platform notifications (`PlatformAlert`). |

Index `notifications_recipient_school_index (notifiable_type, notifiable_id, school_id, read_at)` serves the unread
counts and lists of the notification centre.

**Backfill.** Rows of type `SchoolSubscriptionAlert` (Phase 6/7) already carried the school in their JSON `data`; the
migration copies it into `school_id`. No other row is changed. From Phase 12 on, `SchoolSubscriptionAlert` is stored
through `SchoolDatabaseChannel`, which writes `school_id` directly.

## `2027_01_01_000002_create_communication_tables`

Every table has `school_id` and its model uses `BelongsToSchool`, so the global school scope applies.

| Table | Purpose | Keys and rules |
|---|---|---|
| `announcements` | A school announcement: title, plain-text body, category, important flag, audiences (JSON list), `send_email`, status (`draft`, `scheduled`, `published`, `archived`), `publish_at`, `published_at/by`, `archived_at/by`, `recipient_count`, `created_by`, `updated_by` | ULID `public_id` (route key); unique `(id, school_id)` for composite FKs; indexes on `(school_id, status, publish_at)` and `(school_id, published_at)` |
| `announcement_targets` | Classes and streams that narrow an announcement's teacher, parent and student audiences | Composite FKs to `announcements`, `school_classes`, `class_streams` on `(id, school_id)`: a target is always in the announcement's own school |
| `announcement_recipients` | Who received a published announcement, why (`staff`, `teacher`, `parent`, `student`, `everyone`) and when they read it | Unique `(announcement_id, user_id)`; written once, at publication |
| `notification_preferences` | A member's on/off choice per category and channel, per school | Unique `(school_id, user_id, category, channel)`. Absent row = on. |
| `notification_deliveries` | One row per message, recipient and channel: status (`queued`, `sent`, `failed`, `skipped`), attempts, last error, timestamps, the event and source record. Stores the subject, never the body. | Unique `(school_id, dedupe_key, user_id, channel)`: a message with a dedupe key reaches each person once per channel. `dedupe_key` is nullable (MySQL allows several `NULL`s). |
| `communication_templates` | A school's own wording for one template key (subject and body) | Unique `(school_id, key)`. Absent row = the standard wording in `TemplateKey`. |

Deleting a user removes their preferences and announcement-recipient rows (`cascadeOnDelete`); delivery rows keep the
history with `user_id` set to `null`. Nothing in these tables cascades from student, guardian, staff or academic
records.

## Integrity checks performed

- `php artisan migrate` and `migrate:rollback --step=2` followed by `migrate` on `sms_saas_testing` (MariaDB 10.4).
- The four parallel test databases (`sms_saas_testing_test_1..4`) were migrated forward.
- Development database (`school_management_saas`):
  - **Before:** 113 tables and 1,584 rows.
  - **After `php artisan migrate`:** 119 tables; the six new tables are empty.
  - **`php artisan access:sync`:** added the 4 new permissions (114 → 118) and 42 role grants (1,231 → 1,273). That
    is 14 grants per school across the three schools: 4 each for Proprietor, Headteacher and School Administrator, and
    2 for Assistant Headteacher. The 15 system roles in all three schools match the defaults.
  - **Notification backfill:** 3 existing subscription alerts received their `school_id` (2 for school 1, 1 for
    school 4). The 8 platform alerts keep a null `school_id`.
  - **Unchanged:** all 34 SaaS billing, subscription, SMS wallet, finance and inventory tables have the same row
    counts and `CHECKSUM TABLE` results before and after. No two purchases share an expense.
  - **The full test suite** did not write to it. After the first run, the row counts of all 119 tables and the 34
    checksums were the same as before it. After the second run the 34 checksums were again the same. Two rows were new:
    one `platform.login` audit entry and one session, both for the developer account, made from a browser at 23:53
    while the suite was running. The tests do not use this database.

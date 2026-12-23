# 07 — Database decisions

## Changes to the approved table inventory

| Change | Reason |
|---|---|
| **Removed** `student_guardians` | Duplicates `parent_student`. A guardian is a `parents` row, so the pivot model `parent_student` (with relationship, primary-contact and financial-responsibility flags) is the single source of truth. |
| **Removed** `class_enrollments` | Duplicates `student_enrollments`, which already records a student's class and stream per academic year. One enrolment table avoids two sources of truth. |
| **Renamed** `school_calendars` → `school_calendar_events` | The table stores events and closures, not calendars. |
| **Added** `stored_files` | `student_documents`, `report_cards` and `storage_usage` need a common record of uploaded files and their size. |
| **Added** `school_invitations` | Joining a school by invitation is required by the membership model. |
| **Added** `sms_sender_ids` | SMS senders must be registered per school. |
| `teachers` is a 1:1 extension of `staff` | Teachers are staff with teaching details; avoids duplicating personal data. |
| `parent_student`, `class_subjects` are dedicated pivot models | They carry business data (relationship type, weekly periods). |

Total after changes: **130** tables (3 added, 2 removed, 1 renamed).

## Phase 2 implementation scope

Implemented: `schools`, `school_domains`, `school_profiles`, `school_settings`, `academic_years`, `academic_terms`.
`academic_years` and `academic_terms` were implemented now because nearly every later school-owned table (classes, enrolment, fees, attendance, results, SMS allowance per term) references them.
Not implemented: `school_memberships`, roles/permissions and every business table.

## Key decisions

1. **Authorization package.** Spatie `laravel-permission` with its *teams* feature, using `school_id` as the team key, matches the inventory (`roles`, `permissions`, `model_has_roles`, `model_has_permissions`, `role_has_permissions`). To be confirmed in the authentication phase; nothing is installed yet.
2. **Fortify** stays the authentication layer; it only needs the existing `users` tables.
3. **School status is independent of subscription status.** `schools.status` is the account lifecycle; subscription state lives in `subscriptions`.
4. **Slug reservation.** `schools.slug` is unique across soft-deleted rows too, so a deleted school's subdomain cannot be reused by accident.
5. **One primary domain per school** and **one active year / term per school** are enforced by unique indexes on virtual generated columns, not only in application code.
6. **Composite foreign key** `(academic_year_id, school_id)` guarantees a term cannot belong to a different school than its year. Recommended for future tables that reference school-owned parents.
7. **Date sanity** (`end_date > start_date`) is a CHECK constraint on MySQL 8.0.16+.
8. **Settings as typed key/value rows** (`category`, `setting_key`, `setting_value`, `value_type`) instead of one JSON column; complex configuration gets dedicated tables.
9. **School address** lives on `schools` (needed in lists and documents) and includes `digital_address` for the Ghana Post GPS code; `school_profiles` holds only institutional details, so nothing is duplicated.
10. **Education levels** are not stored on the school; the school's `class_levels` define what it teaches.
11. **Tests run on MySQL** (`sms_saas_testing`) because foreign keys, CHECK constraints and generated-column indexes are MySQL behaviour.
12. **Phase 1 users migration is unchanged.**
13. **Phase 3 corrective migration.** `school_domains.is_active` was missing for tenant resolution; it was added in a new migration (Phase 2 migrations were not edited).
14. **Phase 4 identity tables.** `school_memberships`, `school_invitations`, the Spatie permission tables (official team schema, no custom changes) and the two audit tables were implemented. `school_memberships.membership_type` from the original design was dropped: the role defines what the membership means. `school_invitations` stores an intended role (`intended_role_id`) and a status instead of a membership type. The audit tables use a `metadata` JSON column instead of `changes`.
15. **Platform team id.** Spatie's pivot tables cannot hold NULL team ids, so platform roles use the reserved team id `0` in `roles.school_id` and `model_has_roles.school_id`. School ids start at 1, so there is no collision; there is no foreign key on that column (package schema).
16. **Tenant ownership in code.** The four school-owned implemented models (`school_profiles`, `school_settings`, `academic_years`, `academic_terms`) use the `BelongsToSchool` trait: queries are limited to the current school, `school_id` is set from the server-side context, and it is no longer mass-assignable. `schools` and `school_domains` are platform-owned and are not scoped.

17. **Phase 5 support tables.** `support_tickets` and `support_ticket_messages` were implemented as platform-owned tables with an optional `school_id`, `created_by` and `assigned_to` (global users), `reference` and a status/priority/category enum set. The designed `opened_by` became `created_by`, and categories and a reference number were added. No audit data is stored in tickets.
18. **Notifications table.** The Phase 2 design of a school-owned `notifications` table was replaced by Laravel's standard polymorphic `notifications` table (global, one row per recipient). Platform administrators are the only recipients in Phase 5.
19. **Settings.** `system_settings` stores only keys defined in code (`PlatformSettings`); credentials are intentionally not stored there.
20. **New platform permissions.** `platform.schools.view_details|update|suspend|reactivate`, `platform.users.view|manage`, `platform.roles.view`, `platform.activity.view`, `platform.notifications.view`, `platform.support.view` were added. Existing installations receive them through `php artisan access:sync`, which only adds permissions that did not exist before.

## Status values

Implemented enums (`app/Enums`):

| Enum | Values |
|---|---|
| `SchoolStatus` | `onboarding` (registered, set-up incomplete) · `active` · `suspended` (blocked by the platform, data kept) · `deactivated` (closed) |
| `SchoolType` | `public` · `private` · `faith_based` · `international` |
| `DomainType` | `subdomain` · `custom` |
| `DomainVerificationStatus` | `pending` · `verified` · `failed` |
| `SettingValueType` | `string` · `integer` · `decimal` · `boolean` · `json` |
| `AcademicStatus` | `planned` · `active` (at most one per school) · `closed` |

Enums named in the data dictionary for future tables (for example `StudentStatus`, `FeeInvoiceStatus`, `SubscriptionStatus`) are created in the phase that implements their table, with their meanings documented then.

## Open items

- Confirm the Spatie teams approach and how platform-wide roles (null `school_id`) are represented.
- Decide soft-delete retention periods for `schools`.
- Confirm whether `sms_wallets` and `sms_transactions` should be treated as platform-owned (currently school-owned usage ledgers whose top-ups are sold through platform add-ons).

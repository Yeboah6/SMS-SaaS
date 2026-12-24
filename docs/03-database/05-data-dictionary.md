# 05 — Data dictionary

Implemented tables (Phase 2) are exact. For **designed** tables the lists contain the core columns that define the table's purpose and relationships; the final column list is confirmed in the phase that implements the module. Every school-owned table also has the columns shown (`id`, `school_id`, timestamps) added by convention.

The attendance, examination, timetable, calendar and promotion entries below are the original designs. The tables built in Phase 10 differ from them; their exact columns, keys and checks are in [13-academic-management/database.md](../13-academic-management/database.md) and the migrations `2026_12_28_000001` to `000004`.

Type notation: `(enum)` columns are stored as short strings and cast to a PHP backed enum. `ulid` columns hold public identifiers. Money is `DECIMAL(14,2)` with a `currency` column.


## 5.1 Platform and school structure


### `schools`

**Platform-owned** · Implemented (Phase 2) · soft deletes

Each school registered on the platform; the tenant root.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `public_id` | CHAR(26) | no | unique |
| `name` | VARCHAR(255) | no |  |
| `slug` | VARCHAR(63) | no | unique |
| `code` | VARCHAR(20) | yes | unique |
| `type` | VARCHAR(20) (enum) | no | default `private`; enum `SchoolType` |
| `status` | VARCHAR(20) (enum) | no | default `onboarding`; enum `SchoolStatus` |
| `email` | VARCHAR(255) | yes |  |
| `phone` | VARCHAR(32) | yes |  |
| `address_line` | VARCHAR(255) | yes |  |
| `city` | VARCHAR(100) | yes |  |
| `region` | VARCHAR(100) | yes |  |
| `digital_address` | VARCHAR(16) | yes |  |
| `country` | CHAR(2) | no | default `GH` |
| `timezone` | VARCHAR(64) | no | default `Africa/Accra` |
| `currency` | CHAR(3) | no | default `GHS` |
| `activated_at` | TIMESTAMP | yes |  |
| `suspended_at` | TIMESTAMP | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |
| `deleted_at` | TIMESTAMP | yes |  |

**Indexes:** `(status)`; `(country,region)`; `(name)`

### `school_domains`

**Platform-owned** · Implemented (Phase 2)

Subdomains (and later custom domains) that resolve to a school.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete cascade) |
| `domain` | VARCHAR(253) | no | unique |
| `type` | VARCHAR(20) (enum) | no | default `subdomain`; enum `DomainType` |
| `is_primary` | TINYINT(1) | no | default `0` |
| `is_active` | TINYINT(1) | no | default `1` |
| `verification_status` | VARCHAR(20) (enum) | no | default `pending`; enum `DomainVerificationStatus` |
| `verification_token` | VARCHAR(64) | yes |  |
| `verified_at` | TIMESTAMP | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |
| `primary_school_id` | BIGINT UNSIGNED (generated) | yes |  |

**Unique:** `(primary_school_id)`

**Indexes:** `(school_id,type)` plus an index on each foreign key.

**Note:** primary_school_id is a virtual column `IF(is_primary, school_id, NULL)`; its unique index allows one primary domain per school.

### `school_profiles`

**School-owned** · Implemented (Phase 2)

Institutional profile (identity, registration, branding); one row per school.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | unique; FK → schools.id (on delete cascade) |
| `legal_name` | VARCHAR(255) | yes |  |
| `motto` | VARCHAR(255) | yes |  |
| `description` | TEXT | yes |  |
| `founded_year` | SMALLINT UNSIGNED | yes |  |
| `registration_number` | VARCHAR(64) | yes |  |
| `tax_identification_number` | VARCHAR(32) | yes |  |
| `district` | VARCHAR(100) | yes |  |
| `website` | VARCHAR(255) | yes |  |
| `logo_path` | VARCHAR(255) | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

### `school_settings`

**School-owned** · Implemented (Phase 2)

Typed key/value configuration per school.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete cascade) |
| `category` | VARCHAR(50) | no |  |
| `setting_key` | VARCHAR(100) | no |  |
| `setting_value` | TEXT | yes |  |
| `value_type` | VARCHAR(20) (enum) | no | default `string`; enum `SettingValueType` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(school_id,category,setting_key)`

### `academic_years`

**School-owned** · Implemented (Phase 2)

A school's academic year (for example 2025/2026).

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `name` | VARCHAR(50) | no |  |
| `start_date` | DATE | no |  |
| `end_date` | DATE | no |  |
| `status` | VARCHAR(20) (enum) | no | default `planned`; enum `AcademicStatus` |
| `closed_at` | TIMESTAMP | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |
| `active_school_id` | BIGINT UNSIGNED (generated) | yes |  |

**Unique:** `(school_id,name)`; `(active_school_id)`; `(id,school_id)`

**Indexes:** `(school_id,start_date,end_date)` plus an index on each foreign key.

**Note:** CHECK (end_date > start_date). active_school_id = `IF(status='active', school_id, NULL)` allows one active year per school. (id,school_id) is the target of composite FKs from child tables.

### `academic_terms`

**School-owned** · Implemented (Phase 2)

A term inside an academic year.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `academic_year_id` | BIGINT UNSIGNED | no | FK → academic_years.id (on delete restrict) |
| `name` | VARCHAR(50) | no |  |
| `term_number` | TINYINT UNSIGNED | no |  |
| `start_date` | DATE | no |  |
| `end_date` | DATE | no |  |
| `status` | VARCHAR(20) (enum) | no | default `planned`; enum `AcademicStatus` |
| `closed_at` | TIMESTAMP | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |
| `active_school_id` | BIGINT UNSIGNED (generated) | yes |  |

**Unique:** `(academic_year_id,term_number)`; `(academic_year_id,name)`; `(active_school_id)`; `(id,school_id)`

**Indexes:** `(school_id,start_date,end_date)` plus an index on each foreign key.

**Note:** Composite FK (academic_year_id, school_id) -> academic_years(id, school_id) forces a term to share its year's school. CHECK (end_date > start_date).

### `school_calendar_events`

**School-owned** · Designed

Holidays, closures and school events (renamed from school_calendars).

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `academic_term_id` | BIGINT UNSIGNED | yes | FK → academic_terms.id (on delete set null) |
| `title` | VARCHAR(150) | no |  |
| `event_type` | VARCHAR(30) (enum) | no | enum `CalendarEventType` |
| `starts_on` | DATE | no |  |
| `ends_on` | DATE | yes |  |
| `is_school_closed` | TINYINT(1) | no | default `0` |
| `description` | TEXT | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id,starts_on)` plus an index on each foreign key.

### `school_onboarding_records`

**Platform-owned** · Designed

KEKStudios' record of a school's onboarding steps and sign-off.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | unique; FK → schools.id (on delete restrict) |
| `status` | VARCHAR(30) (enum) | no | enum `OnboardingStatus` |
| `current_step` | VARCHAR(50) | yes |  |
| `assigned_to` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `started_at` | TIMESTAMP | yes |  |
| `completed_at` | TIMESTAMP | yes |  |
| `notes` | TEXT | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(status)` plus an index on each foreign key.

### `school_memberships`

**School-owned** · Implemented (Phase 4)

Links a global user to a school; a user may belong to many schools. Status gates all school access.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `public_id` | CHAR(26) | no | unique |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `user_id` | BIGINT UNSIGNED | no | FK → users.id (on delete restrict) |
| `status` | VARCHAR(20) (enum) | no | default `invited`; enum `MembershipStatus` |
| `invited_at` | TIMESTAMP | yes |  |
| `joined_at` | TIMESTAMP | yes |  |
| `suspended_at` | TIMESTAMP | yes |  |
| `revoked_at` | TIMESTAMP | yes |  |
| `invited_by` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(school_id,user_id)`

**Indexes:** `(user_id,status)`; `(school_id,status)` plus an index on each foreign key.

**Note:** No soft deletes: revoked rows stay as history. Only `active` grants access (invited -> active -> suspended -> active, any -> revoked, revoked -> invited).

### `school_invitations`

**School-owned** · Implemented (Phase 4)

Invitations to join a school. Only the SHA-256 hash of the token is stored.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `public_id` | CHAR(26) | no | unique |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `invited_by` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `email` | VARCHAR(255) | no |  |
| `token_hash` | CHAR(64) | no | unique |
| `intended_role_id` | BIGINT UNSIGNED | no | FK → roles.id (on delete restrict) |
| `status` | VARCHAR(20) (enum) | no | default `pending`; enum `InvitationStatus` |
| `expires_at` | TIMESTAMP | no |  |
| `accepted_at` | TIMESTAMP | yes |  |
| `revoked_at` | TIMESTAMP | yes |  |
| `accepted_by` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id,email)`; `(school_id,status)` plus an index on each foreign key.

**Note:** Expiry is derived from expires_at. intended_role_id must belong to the same school (enforced in the service).

## 5.2 Authentication and authorization


### `users`

**Global / shared** · Exists (Phase 1)

Global user accounts (Laravel default plus account status; one account may belong to many schools).

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `name` | VARCHAR(255) | no |  |
| `email` | VARCHAR(255) | no | unique |
| `email_verified_at` | TIMESTAMP | yes |  |
| `password` | VARCHAR(255) | no |  |
| `status` | VARCHAR(30) (enum) | no | default `active`; enum `UserStatus` |
| `suspended_at` | TIMESTAMP | yes |  |
| `last_login_at` | TIMESTAMP | yes |  |
| `remember_token` | VARCHAR(100) | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(status)`

**Note:** status, suspended_at and last_login_at were added in Phase 4 by a corrective migration; the Phase 1 users migration is unchanged.

### `password_reset_tokens`

**Global / shared** · Exists (Phase 1)

Laravel password reset tokens.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `email` | VARCHAR(255) | no | PK |
| `token` | VARCHAR(255) | no |  |
| `created_at` | TIMESTAMP | yes |  |

### `sessions`

**Global / shared** · Exists (Phase 1)

Laravel database sessions.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | VARCHAR(255) | no | PK |
| `user_id` | BIGINT UNSIGNED | yes | FK → users.id (on delete restrict) |
| `ip_address` | VARCHAR(45) | yes |  |
| `user_agent` | TEXT | yes |  |
| `payload` | LONGTEXT | no |  |
| `last_activity` | INT | no |  |

**Indexes:** `(user_id)`; `(last_activity)` plus an index on each foreign key.

### `roles`

**Global / shared** · Implemented (Phase 4)

Roles (spatie/laravel-permission, teams on). Team key school_id: a school id for school roles, 0 for platform roles.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT | yes |  |
| `name` | VARCHAR(255) | no |  |
| `guard_name` | VARCHAR(255) | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(school_id,name,guard_name)`

**Indexes:** `(school_id)`

**Note:** Package schema, unchanged. School roles are copies per school; platform roles use the reserved team id 0 (config access.platform_team_id).

### `permissions`

**Global / shared** · Implemented (Phase 4)

Permission definitions: the catalogue in the Permission enum (school and platform).

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `name` | VARCHAR(255) | no |  |
| `guard_name` | VARCHAR(255) | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(name,guard_name)`

### `model_has_roles`

**Global / shared** · Implemented (Phase 4)

Role assignments per team (package pivot).

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `role_id` | BIGINT UNSIGNED | no | FK → roles.id (on delete cascade) |
| `model_type` | VARCHAR(255) | no |  |
| `model_id` | BIGINT | no |  |
| `school_id` | BIGINT | no |  |

**Indexes:** `(model_id,model_type)`; `(school_id)` plus an index on each foreign key.

**Note:** Primary key (school_id, role_id, model_id, model_type).

### `model_has_permissions`

**Global / shared** · Implemented (Phase 4)

Direct permission assignments per team (package pivot). Not used by the application.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `permission_id` | BIGINT UNSIGNED | no | FK → permissions.id (on delete cascade) |
| `model_type` | VARCHAR(255) | no |  |
| `model_id` | BIGINT | no |  |
| `school_id` | BIGINT | no |  |

**Indexes:** `(model_id,model_type)`; `(school_id)` plus an index on each foreign key.

**Note:** Primary key (school_id, permission_id, model_id, model_type).

### `role_has_permissions`

**Global / shared** · Implemented (Phase 4)

Role to permission mapping (package pivot).

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `permission_id` | BIGINT UNSIGNED | no | FK → permissions.id (on delete cascade) |
| `role_id` | BIGINT UNSIGNED | no | FK → roles.id (on delete cascade) |

**Note:** Primary key (permission_id, role_id).

### `user_profiles`

**Global / shared** · Designed

Personal details of a user that are not credentials.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `user_id` | BIGINT UNSIGNED | no | unique; FK → users.id (on delete cascade) |
| `phone` | VARCHAR(32) | yes |  |
| `date_of_birth` | DATE | yes |  |
| `gender` | VARCHAR(30) (enum) | yes | enum `Gender` |
| `avatar_path` | VARCHAR(255) | yes |  |
| `locale` | VARCHAR(10) | no | default `en` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

### `login_histories`

**Global / shared** · Designed

Sign-in attempts and sessions for security review.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `user_id` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `school_id` | BIGINT UNSIGNED | yes | FK → schools.id (on delete set null) |
| `email` | VARCHAR(255) | no |  |
| `status` | VARCHAR(30) (enum) | no | enum `LoginStatus` |
| `ip_address` | VARCHAR(45) | yes |  |
| `user_agent` | TEXT | yes |  |
| `occurred_at` | TIMESTAMP | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(user_id,occurred_at)`; `(school_id,occurred_at)` plus an index on each foreign key.

## 5.3 Student management


### `students`

**School-owned** · Designed · soft deletes

Student master record, one per person per school.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `public_id` | CHAR(26) | no | unique |
| `user_id` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `admission_number` | VARCHAR(32) | no |  |
| `first_name` | VARCHAR(100) | no |  |
| `middle_name` | VARCHAR(100) | yes |  |
| `last_name` | VARCHAR(100) | no |  |
| `date_of_birth` | DATE | no |  |
| `gender` | VARCHAR(30) (enum) | no | enum `Gender` |
| `status` | VARCHAR(30) (enum) | no | enum `StudentStatus` |
| `admitted_on` | DATE | yes |  |
| `photo_path` | VARCHAR(255) | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |
| `deleted_at` | TIMESTAMP | yes |  |

**Unique:** `(school_id,admission_number)`

**Indexes:** `(school_id,status)`; `(school_id,last_name,first_name)` plus an index on each foreign key.

### `student_admissions`

**School-owned** · Designed

Admission application and decision for a student.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `student_id` | BIGINT UNSIGNED | no | FK → students.id (on delete restrict) |
| `academic_year_id` | BIGINT UNSIGNED | no | FK → academic_years.id (on delete restrict) |
| `applying_class_level_id` | BIGINT UNSIGNED | yes | FK → class_levels.id (on delete restrict) |
| `status` | VARCHAR(30) (enum) | no | enum `AdmissionStatus` |
| `applied_on` | DATE | no |  |
| `decided_on` | DATE | yes |  |
| `decided_by` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `notes` | TEXT | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id,status)`; `(student_id)` plus an index on each foreign key.

### `student_enrollments`

**School-owned** · Designed

A student's placement in a class for an academic year (replaces class_enrollments).

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `student_id` | BIGINT UNSIGNED | no | FK → students.id (on delete restrict) |
| `academic_year_id` | BIGINT UNSIGNED | no | FK → academic_years.id (on delete restrict) |
| `class_id` | BIGINT UNSIGNED | no | FK → classes.id (on delete restrict) |
| `class_stream_id` | BIGINT UNSIGNED | yes | FK → class_streams.id (on delete restrict) |
| `status` | VARCHAR(30) (enum) | no | enum `EnrollmentStatus` |
| `enrolled_on` | DATE | no |  |
| `left_on` | DATE | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(student_id,academic_year_id)`

**Indexes:** `(school_id,class_id,status)` plus an index on each foreign key.

### `student_documents`

**School-owned** · Designed

Documents attached to a student (birth certificate, reports).

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `student_id` | BIGINT UNSIGNED | no | FK → students.id (on delete restrict) |
| `stored_file_id` | BIGINT UNSIGNED | no | FK → stored_files.id (on delete restrict) |
| `document_type` | VARCHAR(30) (enum) | no | enum `StudentDocumentType` |
| `title` | VARCHAR(150) | no |  |
| `uploaded_by` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)`; `(student_id)` plus an index on each foreign key.

### `student_notes`

**School-owned** · Designed · soft deletes

Dedicated observations and administrative notes about a student.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `student_id` | BIGINT UNSIGNED | no | FK → students.id (on delete restrict) |
| `author_id` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `category` | VARCHAR(30) (enum) | no | enum `StudentNoteCategory` |
| `body` | TEXT | no |  |
| `is_confidential` | TINYINT(1) | no | default `0` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |
| `deleted_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)`; `(student_id,created_at)` plus an index on each foreign key.

### `student_promotions`

**School-owned** · Designed

Promotion or retention of a student between academic years.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `student_id` | BIGINT UNSIGNED | no | FK → students.id (on delete restrict) |
| `from_enrollment_id` | BIGINT UNSIGNED | no | FK → student_enrollments.id (on delete restrict) |
| `to_enrollment_id` | BIGINT UNSIGNED | yes | FK → student_enrollments.id (on delete restrict) |
| `decision` | VARCHAR(30) (enum) | no | enum `PromotionDecision` |
| `decided_by` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `decided_on` | DATE | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)`; `(student_id)` plus an index on each foreign key.

### `student_transfers`

**School-owned** · Designed

Transfers of students into or out of the school.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `student_id` | BIGINT UNSIGNED | no | FK → students.id (on delete restrict) |
| `direction` | VARCHAR(30) (enum) | no | enum `TransferDirection` |
| `other_school_name` | VARCHAR(255) | no |  |
| `transfer_date` | DATE | no |  |
| `reason` | TEXT | yes |  |
| `recorded_by` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(student_id)`; `(school_id,transfer_date)` plus an index on each foreign key.

### `student_status_histories`

**School-owned** · Designed

Append-only history of student status changes.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `student_id` | BIGINT UNSIGNED | no | FK → students.id (on delete restrict) |
| `from_status` | VARCHAR(30) (enum) | yes | enum `StudentStatus` |
| `to_status` | VARCHAR(30) (enum) | no | enum `StudentStatus` |
| `reason` | TEXT | yes |  |
| `changed_by` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `changed_at` | TIMESTAMP | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)`; `(student_id,changed_at)` plus an index on each foreign key.

## 5.4 Parent management


### `parents`

**School-owned** · Designed · soft deletes

A parent or guardian; may be linked to several students.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `public_id` | CHAR(26) | no | unique |
| `user_id` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `first_name` | VARCHAR(100) | no |  |
| `last_name` | VARCHAR(100) | no |  |
| `gender` | VARCHAR(30) (enum) | yes | enum `Gender` |
| `occupation` | VARCHAR(150) | yes |  |
| `status` | VARCHAR(30) (enum) | no | enum `ParentStatus` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |
| `deleted_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id,last_name,first_name)` plus an index on each foreign key.

### `parent_contacts`

**School-owned** · Designed

Phone numbers, emails and addresses of a parent.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `parent_id` | BIGINT UNSIGNED | no | FK → parents.id (on delete restrict) |
| `contact_type` | VARCHAR(30) (enum) | no | enum `ContactType` |
| `value` | VARCHAR(255) | no |  |
| `is_primary` | TINYINT(1) | no | default `0` |
| `is_verified` | TINYINT(1) | no | default `0` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(parent_id,contact_type)`; `(school_id,value)` plus an index on each foreign key.

### `parent_student`

**School-owned** · Designed

Pivot model: relationship between a parent and a student (replaces student_guardians).

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `parent_id` | BIGINT UNSIGNED | no | FK → parents.id (on delete restrict) |
| `student_id` | BIGINT UNSIGNED | no | FK → students.id (on delete restrict) |
| `relationship` | VARCHAR(30) (enum) | no | enum `GuardianRelationship` |
| `is_primary` | TINYINT(1) | no | default `0` |
| `is_financially_responsible` | TINYINT(1) | no | default `0` |
| `can_collect_student` | TINYINT(1) | no | default `0` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(parent_id,student_id)`

**Indexes:** `(school_id)`; `(student_id)` plus an index on each foreign key.

### `parent_notification_preferences`

**School-owned** · Designed

How a parent wants to be notified.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `parent_id` | BIGINT UNSIGNED | no | FK → parents.id (on delete cascade) |
| `channel` | VARCHAR(30) (enum) | no | enum `NotificationChannel` |
| `category` | VARCHAR(30) (enum) | no | enum `NotificationCategory` |
| `is_enabled` | TINYINT(1) | no | default `1` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(parent_id,channel,category)`

**Indexes:** `(school_id)` plus an index on each foreign key.

## 5.5 Teacher and staff management


### `staff`

**School-owned** · Designed · soft deletes

Any employee of the school.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `public_id` | CHAR(26) | no | unique |
| `user_id` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `staff_department_id` | BIGINT UNSIGNED | yes | FK → staff_departments.id (on delete set null) |
| `staff_number` | VARCHAR(32) | no |  |
| `first_name` | VARCHAR(100) | no |  |
| `last_name` | VARCHAR(100) | no |  |
| `gender` | VARCHAR(30) (enum) | yes | enum `Gender` |
| `job_title` | VARCHAR(150) | yes |  |
| `status` | VARCHAR(30) (enum) | no | enum `StaffStatus` |
| `hired_on` | DATE | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |
| `deleted_at` | TIMESTAMP | yes |  |

**Unique:** `(school_id,staff_number)`

**Indexes:** `(school_id,status)` plus an index on each foreign key.

### `staff_departments`

**School-owned** · Designed

Departments such as Teaching, Administration, Accounts.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `name` | VARCHAR(100) | no |  |
| `head_staff_id` | BIGINT UNSIGNED | yes | FK → staff.id (on delete set null) |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(school_id,name)`

### `teachers`

**School-owned** · Designed

Teaching-specific details; extends a staff record (1:1).

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `staff_id` | BIGINT UNSIGNED | no | unique; FK → staff.id (on delete restrict) |
| `qualification` | VARCHAR(150) | yes |  |
| `teacher_registration_number` | VARCHAR(64) | yes |  |
| `employment_type` | VARCHAR(30) (enum) | yes | enum `EmploymentType` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)` plus an index on each foreign key.

### `teacher_assignments`

**School-owned** · Designed

Assignment of a teacher to a role in a year, for example class teacher.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `teacher_id` | BIGINT UNSIGNED | no | FK → teachers.id (on delete restrict) |
| `academic_year_id` | BIGINT UNSIGNED | no | FK → academic_years.id (on delete restrict) |
| `class_id` | BIGINT UNSIGNED | yes | FK → classes.id (on delete restrict) |
| `assignment_type` | VARCHAR(30) (enum) | no | enum `TeacherAssignmentType` |
| `starts_on` | DATE | no |  |
| `ends_on` | DATE | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id,academic_year_id,class_id)` plus an index on each foreign key.

### `staff_employment_histories`

**School-owned** · Designed

Contract and position history of a staff member.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `staff_id` | BIGINT UNSIGNED | no | FK → staff.id (on delete restrict) |
| `job_title` | VARCHAR(150) | no |  |
| `employment_type` | VARCHAR(30) (enum) | no | enum `EmploymentType` |
| `started_on` | DATE | no |  |
| `ended_on` | DATE | yes |  |
| `end_reason` | VARCHAR(255) | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)`; `(staff_id,started_on)` plus an index on each foreign key.

### `staff_school_identities`

**School-owned** · Designed

Internal email-style system identity of a staff member (not a hosted mailbox).

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `staff_id` | BIGINT UNSIGNED | no | FK → staff.id (on delete restrict) |
| `identity` | VARCHAR(255) | no | unique |
| `is_current` | TINYINT(1) | no | default `1` |
| `issued_at` | TIMESTAMP | no |  |
| `revoked_at` | TIMESTAMP | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)`; `(staff_id,is_current)` plus an index on each foreign key.

### `staff_identity_histories`

**School-owned** · Designed

Audit of identity changes for a staff member.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `staff_id` | BIGINT UNSIGNED | no | FK → staff.id (on delete restrict) |
| `staff_school_identity_id` | BIGINT UNSIGNED | no | FK → staff_school_identities.id (on delete restrict) |
| `action` | VARCHAR(30) (enum) | no | enum `IdentityAction` |
| `performed_by` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `performed_at` | TIMESTAMP | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)`; `(staff_id)` plus an index on each foreign key.

## 5.6 Classes and subjects


### `class_levels`

**School-owned** · Designed

Levels offered by the school (KG 1, Primary 4, JHS 2, SHS 1).

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `name` | VARCHAR(100) | no |  |
| `level_order` | SMALLINT | no |  |
| `education_stage` | VARCHAR(30) (enum) | no | enum `EducationStage` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(school_id,name)`

### `classes`

**School-owned** · Designed

A class group in an academic year.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `academic_year_id` | BIGINT UNSIGNED | no | FK → academic_years.id (on delete restrict) |
| `class_level_id` | BIGINT UNSIGNED | no | FK → class_levels.id (on delete restrict) |
| `name` | VARCHAR(100) | no |  |
| `capacity` | SMALLINT UNSIGNED | yes |  |
| `class_teacher_id` | BIGINT UNSIGNED | yes | FK → teachers.id (on delete set null) |
| `status` | VARCHAR(30) (enum) | no | enum `ClassStatus` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(academic_year_id,name)`

**Indexes:** `(school_id,academic_year_id)` plus an index on each foreign key.

### `class_streams`

**School-owned** · Designed

Streams or arms inside a class (A, B, Gold).

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `class_id` | BIGINT UNSIGNED | no | FK → classes.id (on delete restrict) |
| `name` | VARCHAR(50) | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(class_id,name)`

**Indexes:** `(school_id)` plus an index on each foreign key.

### `subjects`

**School-owned** · Designed

Subjects taught at the school.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `name` | VARCHAR(150) | no |  |
| `code` | VARCHAR(20) | yes |  |
| `is_core` | TINYINT(1) | no | default `0` |
| `status` | VARCHAR(30) (enum) | no | enum `ActiveStatus` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(school_id,name)`

### `class_subjects`

**School-owned** · Designed

Pivot model: a subject taught in a class.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `class_id` | BIGINT UNSIGNED | no | FK → classes.id (on delete restrict) |
| `subject_id` | BIGINT UNSIGNED | no | FK → subjects.id (on delete restrict) |
| `is_compulsory` | TINYINT(1) | no | default `1` |
| `weekly_periods` | TINYINT UNSIGNED | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(class_id,subject_id)`

**Indexes:** `(school_id)` plus an index on each foreign key.

### `subject_teacher_assignments`

**School-owned** · Designed

Teacher assigned to teach a class subject.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `class_subject_id` | BIGINT UNSIGNED | no | FK → class_subjects.id (on delete restrict) |
| `teacher_id` | BIGINT UNSIGNED | no | FK → teachers.id (on delete restrict) |
| `academic_term_id` | BIGINT UNSIGNED | yes | FK → academic_terms.id (on delete restrict) |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)`; `(teacher_id)` plus an index on each foreign key.

## 5.7 Attendance


### `attendance_sessions`

**School-owned** · Designed

One attendance-taking occasion for a class or staff group on a date.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `academic_term_id` | BIGINT UNSIGNED | no | FK → academic_terms.id (on delete restrict) |
| `class_id` | BIGINT UNSIGNED | yes | FK → classes.id (on delete restrict) |
| `session_date` | DATE | no |  |
| `period` | VARCHAR(30) (enum) | no | enum `AttendancePeriod` |
| `taken_by` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `status` | VARCHAR(30) (enum) | no | enum `SessionStatus` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(class_id,session_date,period)`

**Indexes:** `(school_id,session_date)` plus an index on each foreign key.

### `student_attendance`

**School-owned** · Designed

A student's mark in an attendance session.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `attendance_session_id` | BIGINT UNSIGNED | no | FK → attendance_sessions.id (on delete restrict) |
| `student_id` | BIGINT UNSIGNED | no | FK → students.id (on delete restrict) |
| `status` | VARCHAR(30) (enum) | no | enum `AttendanceMark` |
| `remarks` | VARCHAR(255) | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(attendance_session_id,student_id)`

**Indexes:** `(school_id)`; `(student_id)` plus an index on each foreign key.

### `staff_attendance`

**School-owned** · Designed

A staff member's attendance on a date.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `staff_id` | BIGINT UNSIGNED | no | FK → staff.id (on delete restrict) |
| `attendance_date` | DATE | no |  |
| `status` | VARCHAR(30) (enum) | no | enum `AttendanceMark` |
| `clock_in` | TIME | yes |  |
| `clock_out` | TIME | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(staff_id,attendance_date)`

**Indexes:** `(school_id)` plus an index on each foreign key.

### `attendance_corrections`

**School-owned** · Designed

Audited correction of an attendance mark.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `correctable_type` | VARCHAR(100) | no |  |
| `correctable_id` | BIGINT | no |  |
| `old_status` | VARCHAR(30) (enum) | no | enum `AttendanceMark` |
| `new_status` | VARCHAR(30) (enum) | no | enum `AttendanceMark` |
| `reason` | TEXT | no |  |
| `corrected_by` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)`; `(correctable_type,correctable_id)` plus an index on each foreign key.

### `attendance_settings`

**School-owned** · Designed

Per-school attendance rules (one row per school).

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `late_after_minutes` | TINYINT UNSIGNED | no |  |
| `absent_after_minutes` | TINYINT UNSIGNED | no |  |
| `notify_parents_on_absence` | TINYINT(1) | no | default `0` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(school_id)`

## 5.8 School financial management


### `fee_categories`

**School-owned** · Designed

Types of fee (tuition, PTA, boarding).

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `name` | VARCHAR(100) | no |  |
| `code` | VARCHAR(20) | yes |  |
| `status` | VARCHAR(30) (enum) | no | enum `ActiveStatus` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(school_id,name)`

### `fee_structures`

**School-owned** · Designed

Amount of a fee for a class level in a term.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `fee_category_id` | BIGINT UNSIGNED | no | FK → fee_categories.id (on delete restrict) |
| `academic_term_id` | BIGINT UNSIGNED | no | FK → academic_terms.id (on delete restrict) |
| `class_level_id` | BIGINT UNSIGNED | yes | FK → class_levels.id (on delete restrict) |
| `currency` | CHAR(3) | no |  |
| `amount` | DECIMAL(14,2) | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(fee_category_id,academic_term_id,class_level_id)`

**Indexes:** `(school_id)` plus an index on each foreign key.

### `student_fee_assignments`

**School-owned** · Designed

Fee structures applied to a student.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `student_id` | BIGINT UNSIGNED | no | FK → students.id (on delete restrict) |
| `fee_structure_id` | BIGINT UNSIGNED | no | FK → fee_structures.id (on delete restrict) |
| `amount_override` | DECIMAL(14,2) | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(student_id,fee_structure_id)`

**Indexes:** `(school_id)` plus an index on each foreign key.

### `fee_invoices`

**School-owned** · Designed

Invoice issued by the school to a student or parent (not a SaaS invoice).

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `public_id` | CHAR(26) | no | unique |
| `student_id` | BIGINT UNSIGNED | no | FK → students.id (on delete restrict) |
| `parent_id` | BIGINT UNSIGNED | yes | FK → parents.id (on delete restrict) |
| `academic_term_id` | BIGINT UNSIGNED | no | FK → academic_terms.id (on delete restrict) |
| `invoice_number` | VARCHAR(40) | no |  |
| `currency` | CHAR(3) | no |  |
| `total_amount` | DECIMAL(14,2) | no |  |
| `amount_paid` | DECIMAL(14,2) | no | default `0` |
| `status` | VARCHAR(30) (enum) | no | enum `FeeInvoiceStatus` |
| `issued_on` | DATE | no |  |
| `due_on` | DATE | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(school_id,invoice_number)`

**Indexes:** `(school_id,status,due_on)`; `(student_id)` plus an index on each foreign key.

### `fee_invoice_items`

**School-owned** · Designed

Lines of a school fee invoice.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `fee_invoice_id` | BIGINT UNSIGNED | no | FK → fee_invoices.id (on delete restrict) |
| `fee_category_id` | BIGINT UNSIGNED | no | FK → fee_categories.id (on delete restrict) |
| `description` | VARCHAR(255) | no |  |
| `quantity` | DECIMAL(8,2) | no | default `1` |
| `unit_amount` | DECIMAL(14,2) | no |  |
| `line_total` | DECIMAL(14,2) | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)`; `(fee_invoice_id)` plus an index on each foreign key.

### `fee_payments`

**School-owned** · Designed

Money received by the school (not a SaaS payment).

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `student_id` | BIGINT UNSIGNED | no | FK → students.id (on delete restrict) |
| `payer_parent_id` | BIGINT UNSIGNED | yes | FK → parents.id (on delete restrict) |
| `currency` | CHAR(3) | no |  |
| `amount` | DECIMAL(14,2) | no |  |
| `method` | VARCHAR(30) (enum) | no | enum `FeePaymentMethod` |
| `reference` | VARCHAR(100) | yes |  |
| `received_on` | DATE | no |  |
| `received_by` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `status` | VARCHAR(30) (enum) | no | enum `FeePaymentStatus` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id,received_on)`; `(student_id)` plus an index on each foreign key.

### `payment_allocations`

**School-owned** · Designed

Splits a fee payment across invoices.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `fee_payment_id` | BIGINT UNSIGNED | no | FK → fee_payments.id (on delete restrict) |
| `fee_invoice_id` | BIGINT UNSIGNED | no | FK → fee_invoices.id (on delete restrict) |
| `amount` | DECIMAL(14,2) | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(fee_payment_id,fee_invoice_id)`

**Indexes:** `(school_id)` plus an index on each foreign key.

### `payment_receipts`

**School-owned** · Designed

Receipt issued for a fee payment.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `fee_payment_id` | BIGINT UNSIGNED | no | unique; FK → fee_payments.id (on delete restrict) |
| `receipt_number` | VARCHAR(40) | no |  |
| `issued_at` | TIMESTAMP | no |  |
| `issued_by` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(school_id,receipt_number)`

### `discounts`

**School-owned** · Designed

Discount definitions.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `name` | VARCHAR(100) | no |  |
| `discount_type` | VARCHAR(30) (enum) | no | enum `DiscountType` |
| `value` | DECIMAL(14,2) | no |  |
| `status` | VARCHAR(30) (enum) | no | enum `ActiveStatus` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)` plus an index on each foreign key.

### `scholarships`

**School-owned** · Designed

Scholarship definitions.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `name` | VARCHAR(150) | no |  |
| `coverage_type` | VARCHAR(30) (enum) | no | enum `DiscountType` |
| `value` | DECIMAL(14,2) | no |  |
| `sponsor` | VARCHAR(150) | yes |  |
| `status` | VARCHAR(30) (enum) | no | enum `ActiveStatus` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)` plus an index on each foreign key.

### `student_scholarships`

**School-owned** · Designed

Scholarship awarded to a student.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `student_id` | BIGINT UNSIGNED | no | FK → students.id (on delete restrict) |
| `scholarship_id` | BIGINT UNSIGNED | no | FK → scholarships.id (on delete restrict) |
| `academic_year_id` | BIGINT UNSIGNED | no | FK → academic_years.id (on delete restrict) |
| `awarded_on` | DATE | no |  |
| `ends_on` | DATE | yes |  |
| `status` | VARCHAR(30) (enum) | no | enum `AwardStatus` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)`; `(student_id)` plus an index on each foreign key.

### `expense_categories`

**School-owned** · Designed

Categories of school expenditure.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `name` | VARCHAR(100) | no |  |
| `status` | VARCHAR(30) (enum) | no | enum `ActiveStatus` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(school_id,name)`

### `expenses`

**School-owned** · Designed

Money spent by the school.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `expense_category_id` | BIGINT UNSIGNED | no | FK → expense_categories.id (on delete restrict) |
| `academic_term_id` | BIGINT UNSIGNED | yes | FK → academic_terms.id (on delete restrict) |
| `currency` | CHAR(3) | no |  |
| `amount` | DECIMAL(14,2) | no |  |
| `spent_on` | DATE | no |  |
| `payee` | VARCHAR(150) | yes |  |
| `description` | TEXT | yes |  |
| `recorded_by` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id,spent_on)` plus an index on each foreign key.

## 5.9 Examinations and results


### `examination_types`

**School-owned** · Designed

Class test, mid-term, end of term, mock.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `name` | VARCHAR(100) | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(school_id,name)`

### `examinations`

**School-owned** · Designed

An examination event in a term.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `academic_term_id` | BIGINT UNSIGNED | no | FK → academic_terms.id (on delete restrict) |
| `examination_type_id` | BIGINT UNSIGNED | no | FK → examination_types.id (on delete restrict) |
| `name` | VARCHAR(150) | no |  |
| `starts_on` | DATE | no |  |
| `ends_on` | DATE | no |  |
| `status` | VARCHAR(30) (enum) | no | enum `ExaminationStatus` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id,academic_term_id)` plus an index on each foreign key.

### `assessment_components`

**School-owned** · Designed

Scored parts of an assessment (class score, exam score) and their weights.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `examination_type_id` | BIGINT UNSIGNED | no | FK → examination_types.id (on delete restrict) |
| `name` | VARCHAR(100) | no |  |
| `max_score` | DECIMAL(6,2) | no |  |
| `weight_percent` | DECIMAL(5,2) | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)` plus an index on each foreign key.

### `student_assessments`

**School-owned** · Designed

A student's score in one component of an examination for a subject.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `examination_id` | BIGINT UNSIGNED | no | FK → examinations.id (on delete restrict) |
| `student_id` | BIGINT UNSIGNED | no | FK → students.id (on delete restrict) |
| `subject_id` | BIGINT UNSIGNED | no | FK → subjects.id (on delete restrict) |
| `assessment_component_id` | BIGINT UNSIGNED | no | FK → assessment_components.id (on delete restrict) |
| `score` | DECIMAL(6,2) | yes |  |
| `recorded_by` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(examination_id,student_id,subject_id,assessment_component_id)`

**Indexes:** `(school_id)` plus an index on each foreign key.

### `grading_scales`

**School-owned** · Designed

Named grading scale.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `name` | VARCHAR(100) | no |  |
| `is_default` | TINYINT(1) | no | default `0` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)` plus an index on each foreign key.

### `grading_scale_items`

**School-owned** · Designed

Grade boundaries of a scale.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `grading_scale_id` | BIGINT UNSIGNED | no | FK → grading_scales.id (on delete restrict) |
| `grade` | VARCHAR(10) | no |  |
| `min_score` | DECIMAL(5,2) | no |  |
| `max_score` | DECIMAL(5,2) | no |  |
| `remark` | VARCHAR(100) | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)` plus an index on each foreign key.

### `examination_results`

**School-owned** · Designed

Computed result of a student for a subject in an examination.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `examination_id` | BIGINT UNSIGNED | no | FK → examinations.id (on delete restrict) |
| `student_id` | BIGINT UNSIGNED | no | FK → students.id (on delete restrict) |
| `subject_id` | BIGINT UNSIGNED | no | FK → subjects.id (on delete restrict) |
| `total_score` | DECIMAL(6,2) | no |  |
| `grade` | VARCHAR(10) | yes |  |
| `position` | SMALLINT | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(examination_id,student_id,subject_id)`

**Indexes:** `(school_id)` plus an index on each foreign key.

### `result_publications`

**School-owned** · Designed

Release of results to parents and students.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `examination_id` | BIGINT UNSIGNED | no | FK → examinations.id (on delete restrict) |
| `class_id` | BIGINT UNSIGNED | yes | FK → classes.id (on delete restrict) |
| `published_at` | TIMESTAMP | no |  |
| `published_by` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `withdrawn_at` | TIMESTAMP | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)` plus an index on each foreign key.

### `report_cards`

**School-owned** · Designed

Generated report card for a student and term.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `student_id` | BIGINT UNSIGNED | no | FK → students.id (on delete restrict) |
| `academic_term_id` | BIGINT UNSIGNED | no | FK → academic_terms.id (on delete restrict) |
| `stored_file_id` | BIGINT UNSIGNED | yes | FK → stored_files.id (on delete set null) |
| `status` | VARCHAR(30) (enum) | no | enum `ReportCardStatus` |
| `remarks` | TEXT | yes |  |
| `generated_at` | TIMESTAMP | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(student_id,academic_term_id)`

**Indexes:** `(school_id)` plus an index on each foreign key.

## 5.10 Timetable


### `timetable_versions`

**School-owned** · Designed

Versioned timetable for a term.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `academic_term_id` | BIGINT UNSIGNED | no | FK → academic_terms.id (on delete restrict) |
| `name` | VARCHAR(100) | no |  |
| `status` | VARCHAR(30) (enum) | no | enum `TimetableStatus` |
| `published_at` | TIMESTAMP | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)` plus an index on each foreign key.

### `timetable_periods`

**School-owned** · Designed

Time slots of the school day.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `name` | VARCHAR(50) | no |  |
| `starts_at` | TIME | no |  |
| `ends_at` | TIME | no |  |
| `period_order` | TINYINT UNSIGNED | no |  |
| `is_break` | TINYINT(1) | no | default `0` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(school_id,period_order)`

### `timetable_rooms`

**School-owned** · Designed

Rooms and venues.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `name` | VARCHAR(100) | no |  |
| `capacity` | SMALLINT UNSIGNED | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(school_id,name)`

### `timetable_entries`

**School-owned** · Designed

A scheduled lesson.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `timetable_version_id` | BIGINT UNSIGNED | no | FK → timetable_versions.id (on delete restrict) |
| `timetable_period_id` | BIGINT UNSIGNED | no | FK → timetable_periods.id (on delete restrict) |
| `timetable_room_id` | BIGINT UNSIGNED | yes | FK → timetable_rooms.id (on delete set null) |
| `class_subject_id` | BIGINT UNSIGNED | no | FK → class_subjects.id (on delete restrict) |
| `teacher_id` | BIGINT UNSIGNED | no | FK → teachers.id (on delete restrict) |
| `day_of_week` | TINYINT UNSIGNED | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(timetable_version_id,class_subject_id,day_of_week,timetable_period_id)`

**Indexes:** `(school_id)`; `(teacher_id,day_of_week)` plus an index on each foreign key.

## 5.11 Book inventory (no library management)


### `book_categories`

**School-owned** · Designed

Categories of books and supplies sold.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `name` | VARCHAR(100) | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(school_id,name)`

### `books`

**School-owned** · Designed · soft deletes

Books and supplies the school sells.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `book_category_id` | BIGINT UNSIGNED | no | FK → book_categories.id (on delete restrict) |
| `title` | VARCHAR(255) | no |  |
| `isbn` | VARCHAR(20) | yes |  |
| `sku` | VARCHAR(40) | no |  |
| `selling_price` | DECIMAL(14,2) | no |  |
| `currency` | CHAR(3) | no |  |
| `status` | VARCHAR(30) (enum) | no | enum `ActiveStatus` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |
| `deleted_at` | TIMESTAMP | yes |  |

**Unique:** `(school_id,sku)`

### `book_stock`

**School-owned** · Designed

Current stock level per book.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `book_id` | BIGINT UNSIGNED | no | unique; FK → books.id (on delete restrict) |
| `quantity_on_hand` | INT | no |  |
| `reorder_level` | INT | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)` plus an index on each foreign key.

### `book_stock_movements`

**School-owned** · Designed

Append-only ledger of stock changes.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `book_id` | BIGINT UNSIGNED | no | FK → books.id (on delete restrict) |
| `movement_type` | VARCHAR(30) (enum) | no | enum `StockMovementType` |
| `quantity` | INT | no |  |
| `reference_type` | VARCHAR(100) | yes |  |
| `reference_id` | BIGINT | yes |  |
| `recorded_by` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)`; `(book_id,created_at)` plus an index on each foreign key.

### `book_purchases`

**School-owned** · Designed

Purchases of stock from suppliers.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `supplier_name` | VARCHAR(150) | no |  |
| `currency` | CHAR(3) | no |  |
| `total_amount` | DECIMAL(14,2) | no |  |
| `purchased_on` | DATE | no |  |
| `status` | VARCHAR(30) (enum) | no | enum `PurchaseStatus` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)` plus an index on each foreign key.

### `book_purchase_items`

**School-owned** · Designed

Lines of a stock purchase.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `book_purchase_id` | BIGINT UNSIGNED | no | FK → book_purchases.id (on delete restrict) |
| `book_id` | BIGINT UNSIGNED | no | FK → books.id (on delete restrict) |
| `quantity` | INT | no |  |
| `unit_cost` | DECIMAL(14,2) | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)` plus an index on each foreign key.

### `book_sales`

**School-owned** · Designed

Sales of books or supplies to a student or parent.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `student_id` | BIGINT UNSIGNED | yes | FK → students.id (on delete restrict) |
| `parent_id` | BIGINT UNSIGNED | yes | FK → parents.id (on delete restrict) |
| `sale_number` | VARCHAR(40) | no |  |
| `currency` | CHAR(3) | no |  |
| `total_amount` | DECIMAL(14,2) | no |  |
| `sold_on` | DATE | no |  |
| `status` | VARCHAR(30) (enum) | no | enum `SaleStatus` |
| `sold_by` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(school_id,sale_number)`

### `book_sale_items`

**School-owned** · Designed

Lines of a book sale.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `book_sale_id` | BIGINT UNSIGNED | no | FK → book_sales.id (on delete restrict) |
| `book_id` | BIGINT UNSIGNED | no | FK → books.id (on delete restrict) |
| `quantity` | INT | no |  |
| `unit_price` | DECIMAL(14,2) | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)` plus an index on each foreign key.

## 5.12 Communications


### `announcements`

**School-owned** · Designed · soft deletes

Announcements published by a school.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `title` | VARCHAR(200) | no |  |
| `body` | TEXT | no |  |
| `audience` | VARCHAR(30) (enum) | no | enum `AudienceType` |
| `status` | VARCHAR(30) (enum) | no | enum `PublishStatus` |
| `publish_at` | TIMESTAMP | yes |  |
| `created_by` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |
| `deleted_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id,status)` plus an index on each foreign key.

### `notification_templates`

**School-owned** · Designed

Message templates (school overrides of platform defaults).

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `code` | VARCHAR(60) | no |  |
| `channel` | VARCHAR(30) (enum) | no | enum `NotificationChannel` |
| `subject` | VARCHAR(200) | yes |  |
| `body` | TEXT | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(school_id,code,channel)`

### `notifications`

**Global / shared** · Implemented (Phase 5)

Laravel's standard database-notification table (replaces the school-owned design). In Phase 5 it holds platform alerts, one row per recipient administrator, so read state is per person. School-level in-app notifications will be modelled in the communications phase.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | CHAR(36) | no | PK (UUID) |
| `type` | VARCHAR(255) | no | notification class |
| `notifiable_type`, `notifiable_id` | VARCHAR(255) / BIGINT UNSIGNED | no | polymorphic recipient (a `User`); indexed together |
| `data` | TEXT | no | JSON: `category`, `title`, `body`, `url` |
| `read_at` | TIMESTAMP | yes |  |
| `created_at`, `updated_at` | TIMESTAMP | yes |  |

### `notification_logs`

**School-owned** · Designed

Record of each notification dispatched.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `notification_template_id` | BIGINT UNSIGNED | yes | FK → notification_templates.id (on delete set null) |
| `channel` | VARCHAR(30) (enum) | no | enum `NotificationChannel` |
| `recipient` | VARCHAR(255) | no |  |
| `status` | VARCHAR(30) (enum) | no | enum `DeliveryStatus` |
| `sent_at` | TIMESTAMP | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id,created_at)` plus an index on each foreign key.

### `communication_messages`

**School-owned** · Designed

Messages composed to groups or individuals.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `sender_id` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `subject` | VARCHAR(200) | yes |  |
| `body` | TEXT | no |  |
| `channel` | VARCHAR(30) (enum) | no | enum `NotificationChannel` |
| `status` | VARCHAR(30) (enum) | no | enum `PublishStatus` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)` plus an index on each foreign key.

### `communication_recipients`

**School-owned** · Designed

Recipients of a communication message.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `communication_message_id` | BIGINT UNSIGNED | no | FK → communication_messages.id (on delete restrict) |
| `recipient_type` | VARCHAR(100) | no |  |
| `recipient_id` | BIGINT | no |  |
| `status` | VARCHAR(30) (enum) | no | enum `DeliveryStatus` |
| `delivered_at` | TIMESTAMP | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)`; `(communication_message_id)` plus an index on each foreign key.

### `email_logs`

**School-owned** · Designed

Emails sent for a school.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `to_address` | VARCHAR(255) | no |  |
| `subject` | VARCHAR(255) | no |  |
| `status` | VARCHAR(30) (enum) | no | enum `DeliveryStatus` |
| `provider_message_id` | VARCHAR(100) | yes |  |
| `sent_at` | TIMESTAMP | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id,created_at)` plus an index on each foreign key.

### `sms_logs`

**School-owned** · Designed

SMS messages sent for a school.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `to_number` | VARCHAR(32) | no |  |
| `message_parts` | TINYINT UNSIGNED | no |  |
| `status` | VARCHAR(30) (enum) | no | enum `DeliveryStatus` |
| `provider_message_id` | VARCHAR(100) | yes |  |
| `sms_transaction_id` | BIGINT UNSIGNED | yes | FK → sms_transactions.id (on delete set null) |
| `sent_at` | TIMESTAMP | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id,created_at)` plus an index on each foreign key.

## 5.13 SaaS subscription management


### `subscription_plans`

**Platform-owned** · Designed

Plans sold by KEKStudios.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `code` | VARCHAR(40) | no | unique |
| `name` | VARCHAR(100) | no |  |
| `description` | TEXT | yes |  |
| `status` | VARCHAR(30) (enum) | no | enum `ActiveStatus` |
| `sort_order` | SMALLINT | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

### `plan_prices`

**Platform-owned** · Designed

Price of a plan per billing interval and currency.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `subscription_plan_id` | BIGINT UNSIGNED | no | FK → subscription_plans.id (on delete restrict) |
| `currency` | CHAR(3) | no |  |
| `billing_interval` | VARCHAR(30) (enum) | no | enum `BillingInterval` |
| `amount` | DECIMAL(14,2) | no |  |
| `valid_from` | DATE | no |  |
| `valid_to` | DATE | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(subscription_plan_id,currency,billing_interval)` plus an index on each foreign key.

### `features`

**Platform-owned** · Designed

Catalogue of platform features that plans can include.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `code` | VARCHAR(60) | no | unique |
| `name` | VARCHAR(100) | no |  |
| `description` | TEXT | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

### `plan_features`

**Platform-owned** · Designed

Features included in a plan.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `subscription_plan_id` | BIGINT UNSIGNED | no | FK → subscription_plans.id (on delete cascade) |
| `feature_id` | BIGINT UNSIGNED | no | FK → features.id (on delete restrict) |
| `is_enabled` | TINYINT(1) | no | default `1` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(subscription_plan_id,feature_id)`

### `plan_limits`

**Platform-owned** · Designed

Numeric limits of a plan (students, storage, SMS per term).

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `subscription_plan_id` | BIGINT UNSIGNED | no | FK → subscription_plans.id (on delete cascade) |
| `limit_key` | VARCHAR(30) (enum) | no | enum `PlanLimitKey` |
| `limit_value` | BIGINT | no |  |
| `unit` | VARCHAR(20) | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(subscription_plan_id,limit_key)`

### `subscriptions`

**Platform-owned** · Designed

A school's subscription to a plan.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `public_id` | CHAR(26) | no | unique |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `subscription_plan_id` | BIGINT UNSIGNED | no | FK → subscription_plans.id (on delete restrict) |
| `plan_price_id` | BIGINT UNSIGNED | no | FK → plan_prices.id (on delete restrict) |
| `status` | VARCHAR(30) (enum) | no | enum `SubscriptionStatus` |
| `started_at` | TIMESTAMP | no |  |
| `ends_at` | TIMESTAMP | yes |  |
| `canceled_at` | TIMESTAMP | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id,status)`; `(status,ends_at)` plus an index on each foreign key.

### `subscription_periods`

**Platform-owned** · Designed

Billing periods of a subscription.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `subscription_id` | BIGINT UNSIGNED | no | FK → subscriptions.id (on delete restrict) |
| `period_start` | DATE | no |  |
| `period_end` | DATE | no |  |
| `status` | VARCHAR(30) (enum) | no | enum `PeriodStatus` |
| `invoice_id` | BIGINT UNSIGNED | yes | FK → invoices.id (on delete restrict) |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(subscription_id,period_start)`

### `subscription_items`

**Platform-owned** · Designed

Components of a subscription (base plan, extra student blocks).

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `subscription_id` | BIGINT UNSIGNED | no | FK → subscriptions.id (on delete restrict) |
| `item_type` | VARCHAR(30) (enum) | no | enum `SubscriptionItemType` |
| `addon_product_id` | BIGINT UNSIGNED | yes | FK → addon_products.id (on delete restrict) |
| `quantity` | INT | no | default `1` |
| `unit_amount` | DECIMAL(14,2) | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

### `subscription_usage`

**Platform-owned** · Designed

Measured usage against limits.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `subscription_id` | BIGINT UNSIGNED | no | FK → subscriptions.id (on delete restrict) |
| `metric` | VARCHAR(30) (enum) | no | enum `UsageMetric` |
| `period_start` | DATE | no |  |
| `period_end` | DATE | no |  |
| `quantity` | BIGINT | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(subscription_id,metric,period_start)`

### `subscription_histories`

**Platform-owned** · Designed

Append-only history of status and plan changes.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `subscription_id` | BIGINT UNSIGNED | no | FK → subscriptions.id (on delete restrict) |
| `from_status` | VARCHAR(30) (enum) | yes | enum `SubscriptionStatus` |
| `to_status` | VARCHAR(30) (enum) | no | enum `SubscriptionStatus` |
| `reason` | VARCHAR(255) | yes |  |
| `changed_by` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `changed_at` | TIMESTAMP | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(subscription_id,changed_at)` plus an index on each foreign key.

### `subscription_events`

**Platform-owned** · Designed

Domain events raised by a subscription.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `subscription_id` | BIGINT UNSIGNED | no | FK → subscriptions.id (on delete restrict) |
| `event_type` | VARCHAR(100) | no |  |
| `payload` | JSON | yes |  |
| `occurred_at` | TIMESTAMP | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(subscription_id,occurred_at)` plus an index on each foreign key.

### `trial_records`

**Platform-owned** · Designed

Trial periods granted to schools.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `subscription_id` | BIGINT UNSIGNED | yes | FK → subscriptions.id (on delete restrict) |
| `starts_at` | TIMESTAMP | no |  |
| `ends_at` | TIMESTAMP | no |  |
| `converted_at` | TIMESTAMP | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)` plus an index on each foreign key.

## 5.14 SaaS billing and payments


### `invoices`

**Platform-owned** · Designed

Platform invoices from KEKStudios to schools.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `public_id` | CHAR(26) | no | unique |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `subscription_id` | BIGINT UNSIGNED | yes | FK → subscriptions.id (on delete restrict) |
| `invoice_number` | VARCHAR(40) | no | unique |
| `currency` | CHAR(3) | no |  |
| `subtotal` | DECIMAL(14,2) | no |  |
| `tax_amount` | DECIMAL(14,2) | no | default `0` |
| `total_amount` | DECIMAL(14,2) | no |  |
| `status` | VARCHAR(30) (enum) | no | enum `InvoiceStatus` |
| `issued_at` | TIMESTAMP | no |  |
| `due_at` | TIMESTAMP | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id,status)`; `(status,due_at)` plus an index on each foreign key.

### `invoice_items`

**Platform-owned** · Designed

Lines of a platform invoice.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `invoice_id` | BIGINT UNSIGNED | no | FK → invoices.id (on delete restrict) |
| `description` | VARCHAR(255) | no |  |
| `item_type` | VARCHAR(30) (enum) | no | enum `SubscriptionItemType` |
| `quantity` | INT | no | default `1` |
| `unit_amount` | DECIMAL(14,2) | no |  |
| `line_total` | DECIMAL(14,2) | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

### `payments`

**Platform-owned** · Designed

Payments received by KEKStudios.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `public_id` | CHAR(26) | no | unique |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `invoice_id` | BIGINT UNSIGNED | yes | FK → invoices.id (on delete restrict) |
| `currency` | CHAR(3) | no |  |
| `amount` | DECIMAL(14,2) | no |  |
| `status` | VARCHAR(30) (enum) | no | enum `PaymentStatus` |
| `paid_at` | TIMESTAMP | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id,status)`; `(invoice_id)` plus an index on each foreign key.

### `payment_gateway_transactions`

**Platform-owned** · Designed

Gateway-side transaction records (Paystack, Flutterwave).

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `payment_id` | BIGINT UNSIGNED | yes | FK → payments.id (on delete restrict) |
| `gateway` | VARCHAR(30) (enum) | no | enum `PaymentGateway` |
| `gateway_reference` | VARCHAR(100) | no |  |
| `status` | VARCHAR(30) (enum) | no | enum `GatewayTransactionStatus` |
| `amount` | DECIMAL(14,2) | no |  |
| `currency` | CHAR(3) | no |  |
| `raw_response` | JSON | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(gateway,gateway_reference)`

### `payment_webhook_events`

**Platform-owned** · Designed

Inbound gateway webhooks, stored for idempotent processing.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `gateway` | VARCHAR(30) (enum) | no | enum `PaymentGateway` |
| `event_id` | VARCHAR(100) | no |  |
| `event_type` | VARCHAR(100) | no |  |
| `payload` | JSON | no |  |
| `processed_at` | TIMESTAMP | yes |  |
| `status` | VARCHAR(30) (enum) | no | enum `WebhookStatus` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(gateway,event_id)`

### `refunds`

**Platform-owned** · Designed

Refunds of platform payments.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `payment_id` | BIGINT UNSIGNED | no | FK → payments.id (on delete restrict) |
| `amount` | DECIMAL(14,2) | no |  |
| `reason` | VARCHAR(255) | yes |  |
| `status` | VARCHAR(30) (enum) | no | enum `RefundStatus` |
| `refunded_at` | TIMESTAMP | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

### `payment_reconciliations`

**Platform-owned** · Designed

Reconciliation of gateway settlements with payments.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `gateway` | VARCHAR(30) (enum) | no | enum `PaymentGateway` |
| `period_start` | DATE | no |  |
| `period_end` | DATE | no |  |
| `expected_amount` | DECIMAL(14,2) | no |  |
| `settled_amount` | DECIMAL(14,2) | no |  |
| `status` | VARCHAR(30) (enum) | no | enum `ReconciliationStatus` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

### `coupons`

**Platform-owned** · Designed

Discount coupons.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `code` | VARCHAR(40) | no | unique |
| `discount_type` | VARCHAR(30) (enum) | no | enum `DiscountType` |
| `value` | DECIMAL(14,2) | no |  |
| `max_redemptions` | INT | yes |  |
| `valid_from` | TIMESTAMP | yes |  |
| `valid_to` | TIMESTAMP | yes |  |
| `status` | VARCHAR(30) (enum) | no | enum `ActiveStatus` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

### `coupon_redemptions`

**Platform-owned** · Designed

Use of a coupon by a school.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `coupon_id` | BIGINT UNSIGNED | no | FK → coupons.id (on delete restrict) |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `invoice_id` | BIGINT UNSIGNED | yes | FK → invoices.id (on delete restrict) |
| `redeemed_at` | TIMESTAMP | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(coupon_id,school_id)`

## 5.15 Add-ons and SMS


### `addon_products`

**Platform-owned** · Designed

Add-ons: student blocks of 50, storage, training, onboarding.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `code` | VARCHAR(40) | no | unique |
| `name` | VARCHAR(100) | no |  |
| `addon_type` | VARCHAR(30) (enum) | no | enum `AddonType` |
| `unit_quantity` | INT | no |  |
| `currency` | CHAR(3) | no |  |
| `unit_price` | DECIMAL(14,2) | no |  |
| `status` | VARCHAR(30) (enum) | no | enum `ActiveStatus` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

### `addon_purchases`

**Platform-owned** · Designed

A school's add-on purchase.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `invoice_id` | BIGINT UNSIGNED | yes | FK → invoices.id (on delete restrict) |
| `status` | VARCHAR(30) (enum) | no | enum `PurchaseStatus` |
| `purchased_at` | TIMESTAMP | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)` plus an index on each foreign key.

### `addon_purchase_items`

**Platform-owned** · Designed

Lines of an add-on purchase.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `addon_purchase_id` | BIGINT UNSIGNED | no | FK → addon_purchases.id (on delete restrict) |
| `addon_product_id` | BIGINT UNSIGNED | no | FK → addon_products.id (on delete restrict) |
| `quantity` | INT | no |  |
| `unit_price` | DECIMAL(14,2) | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

### `sms_packages`

**Platform-owned** · Designed

Purchasable SMS bundles.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `code` | VARCHAR(40) | no | unique |
| `name` | VARCHAR(100) | no |  |
| `sms_units` | INT | no |  |
| `currency` | CHAR(3) | no |  |
| `price` | DECIMAL(14,2) | no |  |
| `status` | VARCHAR(30) (enum) | no | enum `ActiveStatus` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

### `sms_wallets`

**School-owned** · Designed

SMS balance of a school.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `balance` | BIGINT | no | default `0` |
| `reserved` | BIGINT | no | default `0` |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(school_id)`

### `sms_transactions`

**School-owned** · Designed

Ledger of SMS credits and debits.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `sms_wallet_id` | BIGINT UNSIGNED | no | FK → sms_wallets.id (on delete restrict) |
| `transaction_type` | VARCHAR(30) (enum) | no | enum `SmsTransactionType` |
| `units` | BIGINT | no |  |
| `balance_after` | BIGINT | no |  |
| `reference_type` | VARCHAR(100) | yes |  |
| `reference_id` | BIGINT | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id)`; `(sms_wallet_id,created_at)` plus an index on each foreign key.

### `sms_allowance_allocations`

**School-owned** · Designed

Included SMS allowance granted per term.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `sms_wallet_id` | BIGINT UNSIGNED | no | FK → sms_wallets.id (on delete restrict) |
| `academic_term_id` | BIGINT UNSIGNED | no | FK → academic_terms.id (on delete restrict) |
| `units` | BIGINT | no |  |
| `allocated_at` | TIMESTAMP | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(sms_wallet_id,academic_term_id)`

**Indexes:** `(school_id)` plus an index on each foreign key.

### `sms_sender_ids`

**School-owned** · Designed

Registered SMS sender names of a school (added to the inventory).

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `sender_name` | VARCHAR(11) | no |  |
| `status` | VARCHAR(30) (enum) | no | enum `SenderIdStatus` |
| `approved_at` | TIMESTAMP | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(school_id,sender_name)`

### `storage_usage`

**School-owned** · Designed

Measured storage used by a school.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `measured_on` | DATE | no |  |
| `bytes_used` | BIGINT | no |  |
| `file_count` | INT | no |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Unique:** `(school_id,measured_on)`

### `stored_files`

**School-owned** · Designed · soft deletes

Uploaded files of a school; source for storage_usage (added to the inventory).

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `disk` | VARCHAR(30) | no |  |
| `path` | VARCHAR(500) | no |  |
| `original_name` | VARCHAR(255) | no |  |
| `mime_type` | VARCHAR(100) | no |  |
| `size_bytes` | BIGINT | no |  |
| `uploaded_by` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |
| `deleted_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id,created_at)` plus an index on each foreign key.

## 5.16 Platform operations


### `support_tickets`

**Platform-owned** · Implemented (Phase 5)

Support requests handled by KEKStudios. `school_id` links a ticket to the school it concerns; school-facing queries must use `SupportTicket::forSchool()`.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `public_id` | CHAR(26) | no | unique |
| `reference` | VARCHAR(20) | yes | unique; `TKT-000123`, set right after insert |
| `school_id` | BIGINT UNSIGNED | yes | FK → schools.id (on delete restrict) |
| `created_by` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `assigned_to` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `subject` | VARCHAR(255) | no |  |
| `category` | VARCHAR(30) | no | enum `SupportTicketCategory`, default `general` |
| `priority` | VARCHAR(20) | no | enum `SupportTicketPriority`, default `normal` |
| `status` | VARCHAR(30) | no | enum `SupportTicketStatus`, default `open` |
| `resolved_at`, `closed_at` | TIMESTAMP | yes |  |
| `created_at`, `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(status, priority)`; `(school_id, status)`; `(assigned_to, status)`; `(created_at)`.

### `support_ticket_messages`

**Platform-owned** · Implemented (Phase 5)

Messages and internal notes on a ticket.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `support_ticket_id` | BIGINT UNSIGNED | no | FK → support_tickets.id (on delete restrict) |
| `user_id` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `body` | TEXT | no |  |
| `is_internal` | TINYINT(1) | no | default `0`; internal notes are never shown to schools |
| `created_at`, `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(support_ticket_id, created_at)`.

### `platform_announcements`

**Platform-owned** · Designed

Announcements from KEKStudios to schools.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `title` | VARCHAR(200) | no |  |
| `body` | TEXT | no |  |
| `status` | VARCHAR(30) (enum) | no | enum `PublishStatus` |
| `publish_at` | TIMESTAMP | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

### `school_audit_logs`

**School-owned** · Implemented (Phase 4)

Audit trail of identity and authorization actions inside a school.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `school_id` | BIGINT UNSIGNED | no | FK → schools.id (on delete restrict) |
| `user_id` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `action` | VARCHAR(100) | no |  |
| `auditable_type` | VARCHAR(100) | yes |  |
| `auditable_id` | BIGINT | yes |  |
| `metadata` | JSON | yes |  |
| `ip_address` | VARCHAR(45) | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id,created_at)`; `(school_id,action)`; `(auditable_type,auditable_id)` plus an index on each foreign key.

**Note:** Append-only. Secrets (passwords, tokens, hashes) are stripped before writing.

### `platform_audit_logs`

**Platform-owned** · Implemented (Phase 4)

Audit trail of platform-level actions and platform role changes.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `user_id` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `school_id` | BIGINT UNSIGNED | yes | FK → schools.id (on delete set null) |
| `action` | VARCHAR(100) | no |  |
| `auditable_type` | VARCHAR(100) | yes |  |
| `auditable_id` | BIGINT | yes |  |
| `metadata` | JSON | yes |  |
| `ip_address` | VARCHAR(45) | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(school_id,created_at)`; `(user_id,created_at)`; `(action,created_at)` plus an index on each foreign key.

### `system_settings`

**Global / shared** · Implemented (Phase 5)

Platform configuration. Only keys defined in `PlatformSettings::definitions()` can be stored; no credentials or provider secrets.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `setting_key` | VARCHAR(100) | no | unique, dotted (`general.platform_name`) |
| `setting_value` | TEXT | yes |  |
| `value_type` | VARCHAR(20) | no | `string`, `boolean` or `json`; default `string` |
| `updated_by` | BIGINT UNSIGNED | yes | FK → users.id (on delete set null) |
| `created_at`, `updated_at` | TIMESTAMP | yes |  |

### `scheduled_tasks`

**Platform-owned** · Designed

Run history of scheduled platform jobs.

| Column | Type | Null | Constraints / notes |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | PK |
| `task` | VARCHAR(100) | no |  |
| `status` | VARCHAR(30) (enum) | no | enum `TaskRunStatus` |
| `started_at` | TIMESTAMP | no |  |
| `finished_at` | TIMESTAMP | yes |  |
| `output` | TEXT | yes |  |
| `created_at` | TIMESTAMP | yes |  |
| `updated_at` | TIMESTAMP | yes |  |

**Indexes:** `(task,started_at)`

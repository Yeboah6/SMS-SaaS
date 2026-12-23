# 03 — Complete table inventory

130 logical tables: **86 school-owned**, **33 platform-owned**, **11 global**. Only the tables marked *Implemented (Phase n)* or *Exists (Phase 1)* are in MySQL; everything marked *Designed* is a plan and has no migration yet. Laravel framework tables (`cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`) also exist but are not part of the logical inventory.

Ownership: **S** = carries `school_id`, **P** = belongs to KEKStudios (may reference a school), **G** = shared across the platform.


## 5.1 Platform and school structure

| Table | Own. | Purpose | Soft delete | Status |
|---|---|---|---|---|
| `schools` | P | Each school registered on the platform; the tenant root. | yes | Implemented (Phase 2) |
| `school_domains` | P | Subdomains (and later custom domains) that resolve to a school. | no | Implemented (Phase 2) |
| `school_profiles` | S | Institutional profile (identity, registration, branding); one row per school. | no | Implemented (Phase 2) |
| `school_settings` | S | Typed key/value configuration per school. | no | Implemented (Phase 2) |
| `academic_years` | S | A school's academic year (for example 2025/2026). | no | Implemented (Phase 2) |
| `academic_terms` | S | A term inside an academic year. | no | Implemented (Phase 2) |
| `school_calendar_events` | S | Holidays, closures and school events (renamed from school_calendars). | no | Designed |
| `school_onboarding_records` | P | KEKStudios' record of a school's onboarding steps and sign-off. | no | Designed |
| `school_memberships` | S | Links a global user to a school; a user may belong to many schools. Status gates all school access. | no | Implemented (Phase 4) |
| `school_invitations` | S | Invitations to join a school. Only the SHA-256 hash of the token is stored. | no | Implemented (Phase 4) |

## 5.2 Authentication and authorization

| Table | Own. | Purpose | Soft delete | Status |
|---|---|---|---|---|
| `users` | G | Global user accounts (Laravel default plus account status; one account may belong to many schools). | no | Exists (Phase 1) |
| `password_reset_tokens` | G | Laravel password reset tokens. | no | Exists (Phase 1) |
| `sessions` | G | Laravel database sessions. | no | Exists (Phase 1) |
| `roles` | G | Roles (spatie/laravel-permission, teams on). Team key school_id: a school id for school roles, 0 for platform roles. | no | Implemented (Phase 4) |
| `permissions` | G | Permission definitions: the catalogue in the Permission enum (school and platform). | no | Implemented (Phase 4) |
| `model_has_roles` | G | Role assignments per team (package pivot). | no | Implemented (Phase 4) |
| `model_has_permissions` | G | Direct permission assignments per team (package pivot). Not used by the application. | no | Implemented (Phase 4) |
| `role_has_permissions` | G | Role to permission mapping (package pivot). | no | Implemented (Phase 4) |
| `user_profiles` | G | Personal details of a user that are not credentials. | no | Designed |
| `login_histories` | G | Sign-in attempts and sessions for security review. | no | Designed |

## 5.3 Student management

Implemented in Phase 9 (see [docs/12-core-school-administration](../12-core-school-administration/architecture.md)).

| Table | Own. | Purpose | Soft delete | Status |
|---|---|---|---|---|
| `students` | S | Student master record, one per person per school; status, admission number, encrypted medical and support fields. | yes | Implemented (Phase 9) |
| `student_enrolments` | S | A student's placement in an academic year, class and stream; at most one active per student (virtual column). Replaces the designed `student_enrollments` and `student_admissions`. | no | Implemented (Phase 9) |
| `student_class_assignments` | S | History of class and stream assignments within an enrolment; one open row per enrolment. | no | Implemented (Phase 9) |
| `student_notes` | S | Notes with category, visibility, encrypted body and optional attachment. | yes | Implemented (Phase 9) |
| `student_note_revisions` | S | Previous versions of edited notes. | no | Implemented (Phase 9) |
| `school_documents` | S | Private documents of students and staff (replaces the designed `student_documents`). | yes | Implemented (Phase 9) |
| `data_imports` | S | Import runs: file, options, status and counts. | no | Implemented (Phase 9) |
| `data_import_rows` | S | Rows of an import with encrypted payload, status and errors. | no | Implemented (Phase 9) |
| `student_promotions` | S | Promotion or retention of a student between academic years. | no | Designed (later phase) |
| `student_transfers`, `student_status_histories` | S | Not needed: transfers are enrolment end states, and status changes are in the audit log. | — | Not built |

## 5.4 Parent management

| Table | Own. | Purpose | Soft delete | Status |
|---|---|---|---|---|
| `guardians` | S | A parent or guardian contact (replaces the designed `parents` and `parent_contacts`); `user_id` reserved for the portal. | yes | Implemented (Phase 9) |
| `guardian_student` | S | Link with relationship and flags (primary, emergency, pickup, academic, financial); one primary per student. Replaces `parent_student`. | no | Implemented (Phase 9) |
| `parent_notification_preferences` | S | How a parent wants to be notified. | no | Designed (later phase) |

## 5.5 Teacher and staff management

| Table | Own. | Purpose | Soft delete | Status |
|---|---|---|---|---|
| `staff_members` | S | Every employee, teaching and non-teaching (`category`); replaces the designed `staff` and `teachers`. | yes | Implemented (Phase 9) |
| `staff_identities` | S | Internal identities (not mailboxes), active and retired; unique platform-wide. Replaces `staff_school_identities` and `staff_identity_histories`. | no | Implemented (Phase 9) |
| `school_sequences` | S | Per-school counters for admission and staff numbers. | no | Implemented (Phase 9) |
| `teaching_assignments` | S | A teacher's current classes and subjects (replaces `teacher_assignments` and `subject_teacher_assignments`). | no | Implemented (Phase 9) |
| `staff_departments`, `staff_employment_histories` | S | Department is a text field; employment changes are in the audit log. | — | Not built |

## 5.6 Classes and subjects

| Table | Own. | Purpose | Soft delete | Status |
|---|---|---|---|---|
| `school_classes` | S | A class of the school, with level, optional capacity and class teacher (replaces `classes` and `class_levels`). | no | Implemented (Phase 9) |
| `class_streams` | S | Streams inside a class. | no | Implemented (Phase 9) |
| `subjects` | S | Subjects taught at the school. | no | Implemented (Phase 9) |
| `class_subject` | S | A subject taught in a class, compulsory or optional (replaces `class_subjects`). | no | Implemented (Phase 9) |

## 5.7 Attendance

| Table | Own. | Purpose | Soft delete | Status |
|---|---|---|---|---|
| `attendance_sessions` | S | One attendance-taking occasion for a class or staff group on a date. | no | Designed |
| `student_attendance` | S | A student's mark in an attendance session. | no | Designed |
| `staff_attendance` | S | A staff member's attendance on a date. | no | Designed |
| `attendance_corrections` | S | Audited correction of an attendance mark. | no | Designed |
| `attendance_settings` | S | Per-school attendance rules (one row per school). | no | Designed |

## 5.8 School financial management

| Table | Own. | Purpose | Soft delete | Status |
|---|---|---|---|---|
| `fee_categories` | S | Types of fee (tuition, PTA, boarding). | no | Designed |
| `fee_structures` | S | Amount of a fee for a class level in a term. | no | Designed |
| `student_fee_assignments` | S | Fee structures applied to a student. | no | Designed |
| `fee_invoices` | S | Invoice issued by the school to a student or parent (not a SaaS invoice). | no | Designed |
| `fee_invoice_items` | S | Lines of a school fee invoice. | no | Designed |
| `fee_payments` | S | Money received by the school (not a SaaS payment). | no | Designed |
| `payment_allocations` | S | Splits a fee payment across invoices. | no | Designed |
| `payment_receipts` | S | Receipt issued for a fee payment. | no | Designed |
| `discounts` | S | Discount definitions. | no | Designed |
| `scholarships` | S | Scholarship definitions. | no | Designed |
| `student_scholarships` | S | Scholarship awarded to a student. | no | Designed |
| `expense_categories` | S | Categories of school expenditure. | no | Designed |
| `expenses` | S | Money spent by the school. | no | Designed |

## 5.9 Examinations and results

| Table | Own. | Purpose | Soft delete | Status |
|---|---|---|---|---|
| `examination_types` | S | Class test, mid-term, end of term, mock. | no | Designed |
| `examinations` | S | An examination event in a term. | no | Designed |
| `assessment_components` | S | Scored parts of an assessment (class score, exam score) and their weights. | no | Designed |
| `student_assessments` | S | A student's score in one component of an examination for a subject. | no | Designed |
| `grading_systems` | S | Named grading scale of a school, one default per school (replaces the designed `grading_scales`). | no | Implemented (Phase 8) |
| `grading_bands` | S | Grades of a scale with inclusive score ranges; composite FK to its scale and school (replaces `grading_scale_items`). | no | Implemented (Phase 8) |
| `examination_results` | S | Computed result of a student for a subject in an examination. | no | Designed |
| `result_publications` | S | Release of results to parents and students. | no | Designed |
| `report_cards` | S | Generated report card for a student and term. | no | Designed |

## 5.10 Timetable

| Table | Own. | Purpose | Soft delete | Status |
|---|---|---|---|---|
| `timetable_versions` | S | Versioned timetable for a term. | no | Designed |
| `timetable_periods` | S | Time slots of the school day. | no | Designed |
| `timetable_rooms` | S | Rooms and venues. | no | Designed |
| `timetable_entries` | S | A scheduled lesson. | no | Designed |

## 5.11 Book inventory (no library management)

| Table | Own. | Purpose | Soft delete | Status |
|---|---|---|---|---|
| `book_categories` | S | Categories of books and supplies sold. | no | Designed |
| `books` | S | Books and supplies the school sells. | yes | Designed |
| `book_stock` | S | Current stock level per book. | no | Designed |
| `book_stock_movements` | S | Append-only ledger of stock changes. | no | Designed |
| `book_purchases` | S | Purchases of stock from suppliers. | no | Designed |
| `book_purchase_items` | S | Lines of a stock purchase. | no | Designed |
| `book_sales` | S | Sales of books or supplies to a student or parent. | no | Designed |
| `book_sale_items` | S | Lines of a book sale. | no | Designed |

## 5.12 Communications

| Table | Own. | Purpose | Soft delete | Status |
|---|---|---|---|---|
| `announcements` | S | Announcements published by a school. | yes | Designed |
| `notification_templates` | S | Message templates (school overrides of platform defaults). | no | Designed |
| `notifications` | G | In-app notifications to users (Laravel database notifications). | no | Implemented (Phase 5) |
| `notification_logs` | S | Record of each notification dispatched. | no | Designed |
| `communication_messages` | S | Messages composed to groups or individuals. | no | Designed |
| `communication_recipients` | S | Recipients of a communication message. | no | Designed |
| `email_logs` | S | Emails sent for a school. | no | Designed |
| `sms_logs` | S | SMS messages sent for a school. | no | Designed |

## 5.13 SaaS subscription management

Implemented in Phase 6 (see [docs/09-saas-subscriptions](../09-saas-subscriptions/architecture.md)). The design was consolidated while implementing it; superseded design names are listed at the end of the table.

| Table | Own. | Purpose | Soft delete | Status |
|---|---|---|---|---|
| `subscription_plans` | P | Plans sold by KEKStudios (capacity, SMS allowance, storage on the plan row). | no | Implemented (Phase 6) |
| `plan_features` | P | Feature keys included in a plan (keys defined in code, `Feature` enum). | no | Implemented (Phase 6) |
| `prices` | P | Price history of plans and add-ons per frequency and currency. | no | Implemented (Phase 6) |
| `school_subscriptions` | S | A school's single subscription (status, plan, period, trial, grace, snapshot). | no | Implemented (Phase 6) |
| `subscription_periods` | S | Trial and paid periods of a subscription. | no | Implemented (Phase 6) |
| `subscription_changes` | S | Upgrades and downgrades. | no | Implemented (Phase 6) |
| `subscription_billing_actions` | S | Payment requests awaiting a verified payment. | no | Implemented (Phase 6) |
| `subscription_events` | S | Append-only subscription history. | no | Implemented (Phase 6) |
| `plan_prices`, `features`, `plan_limits`, `subscriptions`, `subscription_items`, `subscription_histories`, `trial_records` | — | Superseded by the tables above (`prices`, `Feature` enum, plan columns, `school_subscriptions`, `subscription_addons`, `subscription_events`, trial columns). | — | Not built |
| `subscription_usage` | S | Measured usage against limits. | no | Designed (usage measurement arrives with the modules) |

## 5.14 SaaS billing and payments

Implemented in Phase 7 (see [docs/10-payment-and-billing](../10-payment-and-billing/architecture.md)). Invoices, payments, attempts, receipts and refunds carry `school_id` (they are a school's own billing records, scoped like every school-owned table); webhook events are platform-owned. Superseded design names are listed at the end of the table.

| Table | Own. | Purpose | Soft delete | Status |
|---|---|---|---|---|
| `invoices` | S | Invoice from KEKStudios to a school, one per billing action, with a snapshot of issuer, school and items. | no | Implemented (Phase 7) |
| `payments` | S | The payment of one invoice: amount, normalised status, provider references, refunds, review flag. | no | Implemented (Phase 7) |
| `payment_attempts` | S | Each hosted checkout started with a provider (Paystack reference / Flutterwave tx_ref). | no | Implemented (Phase 7) |
| `receipts` | S | Immutable receipt for a confirmed payment. | no | Implemented (Phase 7) |
| `refunds` | S | Full and partial refunds through the original provider; one open refund per payment. | no | Implemented (Phase 7) |
| `payment_webhook_events` | P | Inbound provider webhooks (normalised fields only), unique per provider and dedupe key. | no | Implemented (Phase 7) |
| `invoice_items`, `payment_gateway_transactions`, `payment_reconciliations` | — | Superseded: items live in the invoice snapshot (one item per billing action), gateway transactions are `payment_attempts`, reconciliation is done on the live records (review flag, provider lookup). | — | Not built |
| `coupons` | P | Discount coupons. | no | Designed |
| `coupon_redemptions` | P | Use of a coupon by a school. | no | Designed |

## 5.14a School onboarding

Implemented in Phase 8 (see [docs/11-school-onboarding](../11-school-onboarding/architecture.md)).

| Table | Own. | Purpose | Soft delete | Status |
|---|---|---|---|---|
| `school_registrations` | P | Unconfirmed public registrations: encrypted payload, hashed link token and password (erased when finished), expiry. Becomes a school only after email confirmation. | no | Implemented (Phase 8) |
| `school_onboardings` | S | Set-up progress of one school: status, source, steps, selected plan, timestamps. | no | Implemented (Phase 8) |

Phase 8 also added `users.phone`; `school_profiles.category`, `education_levels`, `postal_address`, `primary_color`, `secondary_color`; and `academic_years.code` / `academic_terms.code`.

## 5.15 Add-ons and SMS

| Table | Own. | Purpose | Soft delete | Status |
|---|---|---|---|---|
| `addons` | P | Add-ons: student blocks of 50, storage, SMS top-ups, training, onboarding (replaces `addon_products`, `sms_packages`). | no | Implemented (Phase 6) |
| `plan_addons` | P | Add-ons offered on each plan. | no | Implemented (Phase 6) |
| `subscription_addons` | S | A school's add-on purchase (replaces `addon_purchases`, `addon_purchase_items`). | no | Implemented (Phase 6) |
| `sms_wallets` | S | SMS balance of a school. | no | Implemented (Phase 6) |
| `sms_wallet_transactions` | S | Immutable ledger of SMS credits and debits; termly allowances are ledger rows unique per academic term (replaces `sms_transactions`, `sms_allowance_allocations`). | no | Implemented (Phase 6) |
| `sms_sender_ids` | S | Registered SMS sender names of a school (added to the inventory). | no | Designed |
| `storage_usage` | S | Measured storage used by a school. | no | Designed |
| `stored_files` | S | Uploaded files of a school; source for storage_usage (added to the inventory). | yes | Designed |

## 5.16 Platform operations

| Table | Own. | Purpose | Soft delete | Status |
|---|---|---|---|---|
| `support_tickets` | P | Support requests raised by schools to KEKStudios. | no | Implemented (Phase 5) |
| `support_ticket_messages` | P | Messages on a support ticket. | no | Implemented (Phase 5) |
| `platform_announcements` | P | Announcements from KEKStudios to schools. | no | Designed |
| `school_audit_logs` | S | Audit trail of identity and authorization actions inside a school. | no | Implemented (Phase 4) |
| `platform_audit_logs` | P | Audit trail of platform-level actions and platform role changes. | no | Implemented (Phase 4) |
| `system_settings` | G | Global platform configuration. | no | Implemented (Phase 5) |
| `scheduled_tasks` | P | Run history of scheduled platform jobs. | no | Designed |

# 06 — Migration register

Status: **Implemented** = migration exists and was written in this phase; **Phase 1** = Laravel default migration, unchanged.
No existing migration was modified or deleted.

| Migration | Tables | Purpose | Depends on | Status |
|---|---|---|---|---|
| `0001_01_01_000000_create_users_table` | `users`, `password_reset_tokens`, `sessions` | Laravel authentication and sessions | – | Phase 1 |
| `0001_01_01_000001_create_cache_table` | `cache`, `cache_locks` | Database cache | – | Phase 1 |
| `0001_01_01_000002_create_jobs_table` | `jobs`, `job_batches`, `failed_jobs` | Database queue | – | Phase 1 |
| `2026_12_13_000001_create_schools_table` | `schools` | Tenant root; lifecycle status, locale defaults, soft deletes | – | Implemented |
| `2026_12_13_000002_create_school_domains_table` | `school_domains` | Domains and subdomains; one primary per school (generated column) | `schools` | Implemented |
| `2026_12_13_000003_create_school_profiles_table` | `school_profiles` | One-to-one institutional profile | `schools` | Implemented |
| `2026_12_13_000004_create_school_settings_table` | `school_settings` | Typed settings, unique per school/category/key | `schools` | Implemented |
| `2026_12_13_000005_create_academic_years_table` | `academic_years` | Academic years; one active per school; date CHECK on MySQL | `schools` | Implemented |
| `2026_12_13_000006_create_academic_terms_table` | `academic_terms` | Terms; composite FK to the year's school; one active per school | `schools`, `academic_years` | Implemented |
| `2026_12_14_000001_add_is_active_to_school_domains_table` | `school_domains` (adds `is_active`) | Phase 3 corrective migration: lets a domain be switched off without deleting it | `school_domains` | Implemented |
| `2026_12_15_000001_add_account_status_to_users_table` | `users` (adds `status`, `suspended_at`, `last_login_at`) | Phase 4 corrective migration: global account status | `users` | Implemented |
| `2026_12_15_000002_create_permission_tables` | `permissions`, `roles`, `model_has_permissions`, `model_has_roles`, `role_has_permissions` | spatie/laravel-permission schema with teams (team key `school_id`) | `users` | Implemented |
| `2026_12_15_000003_create_school_memberships_table` | `school_memberships` | User to school relationship and status | `schools`, `users` | Implemented |
| `2026_12_15_000004_create_school_invitations_table` | `school_invitations` | Hashed-token invitations with an intended role | `schools`, `users`, `roles` | Implemented |
| `2026_12_15_000005_create_audit_log_tables` | `school_audit_logs`, `platform_audit_logs` | Minimum audit foundation for identity and authorization events (full audit module: later phase) | `schools`, `users` | Implemented |
| `2026_12_16_000001_create_notifications_table` | `notifications` | Laravel database notifications (platform alerts) | – | Implemented |
| `2026_12_16_000002_create_support_tables` | `support_tickets`, `support_ticket_messages` | Platform-side support tickets and messages | `schools`, `users` | Implemented |
| `2026_12_16_000003_create_system_settings_table` | `system_settings` | Typed platform settings (no secrets) | `users` | Implemented |
| `2026_12_22_000001_create_subscription_catalogue_tables` | `subscription_plans`, `addons`, `prices`, `plan_features`, `plan_addons` | Plan and add-on catalogue, price history (Phase 6) | `users` | Implemented |
| `2026_12_22_000002_create_school_subscription_tables` | `school_subscriptions`, `subscription_billing_actions`, `subscription_periods`, `subscription_changes`, `subscription_addons`, `subscription_events` | School subscriptions, payment requests, history (Phase 6) | `schools`, catalogue, `users` | Implemented |
| `2026_12_22_000003_create_sms_wallet_tables` | `sms_wallets`, `sms_wallet_transactions` | SMS wallet and ledger (Phase 6) | `schools`, `academic_terms`, subscriptions | Implemented |
| `2026_12_23_000001_create_payment_tables` | `invoices`, `payments`, `payment_attempts`, `receipts`, `refunds`, `payment_webhook_events` | SaaS invoices, payments, provider attempts, receipts, refunds, webhooks (Phase 7) | `schools`, `school_subscriptions`, `subscription_billing_actions`, `users` | Implemented |
| `2026_12_24_000001_add_onboarding_columns_to_school_tables` | `users`, `school_profiles`, `academic_years`, `academic_terms` (columns) | Administrator phone, school type and levels, branding colours, calendar codes (Phase 8) | existing tables | Implemented |
| `2026_12_24_000002_create_onboarding_tables` | `school_registrations`, `school_onboardings`, `grading_systems`, `grading_bands` | Public registrations, onboarding progress, grading scales (Phase 8) | `schools`, `users`, `subscription_plans` | Implemented |
| `2026_12_26_000001_create_staff_tables` | `school_sequences`, `staff_members`, `staff_identities` | Numbering sequences, teachers and staff, internal identities (Phase 9) | `schools`, `users`, `school_invitations` | Implemented |
| `2026_12_26_000002_create_class_and_subject_tables` | `school_classes`, `class_streams`, `subjects`, `class_subject`, `teaching_assignments` | Classes, streams, subjects and teaching assignments (Phase 9) | `schools`, `staff_members` | Implemented |
| `2026_12_26_000003_create_student_tables` | `students`, `guardians`, `guardian_student`, `student_enrolments`, `student_class_assignments`, `student_notes`, `student_note_revisions`, `school_documents`, `data_imports`, `data_import_rows` | Students, guardians, enrolments and history, notes, documents, imports (Phase 9) | `schools`, `users`, `academic_years`, `school_classes`, `class_streams`, `staff_members` | Implemented |
| `2026_12_28_000001_extend_academic_structure` | `grading_bands` (adds `grade_point`), `teaching_assignments` (streams, history columns, open-only unique key), `school_calendar_events` | Grade points, assignment history, school calendar events (Phase 10) | `schools`, `academic_years`, `class_streams`, `users` | Implemented |
| `2026_12_28_000002_create_promotion_and_attendance_tables` | `promotion_batches`, `student_promotions`, `attendance_sessions`, `student_attendance`, `staff_attendance`, `attendance_corrections` | Promotion runs and history, class registers, staff attendance, audited corrections (Phase 10) | `schools`, `academic_years`, `academic_terms`, `school_classes`, `class_streams`, `students`, `student_enrolments`, `staff_members`, `users` | Implemented |
| `2026_12_28_000003_create_examination_tables` | `examination_types`, `examinations`, `assessment_components`, `examination_papers`, `assessment_marks`, `assessment_mark_revisions`, `result_publications`, `examination_results`, `report_cards` | Examinations, weighted marks with revisions, published results, versioned report cards (Phase 10) | `schools`, `academic_years`, `academic_terms`, `grading_systems`, `school_classes`, `class_streams`, `subjects`, `staff_members`, `students`, `student_enrolments`, `users` | Implemented |
| `2026_12_28_000004_create_timetable_tables` | `timetable_periods`, `timetable_rooms`, `timetable_entries` | Periods and breaks, rooms, lessons per term with clash keys (Phase 10) | `schools`, `academic_terms`, `school_classes`, `class_streams`, `subjects`, `staff_members`, `users` | Implemented |
| `2026_12_30_000001_create_fee_tables` | `school_payment_methods`, `fee_categories`, `fee_structures`, `fee_structure_classes`, `student_fee_assignments`, `discounts`, `scholarships`, `student_scholarships`, `fee_invoices`, `fee_invoice_items` | Payment methods, fee set-up, discounts and scholarships, student invoices (Phase 11) | `schools`, `academic_years`, `academic_terms`, `school_classes`, `class_streams`, `students`, `users` | Implemented |
| `2026_12_30_000002_create_fee_payment_and_expense_tables` | `fee_payments`, `fee_payment_allocations`, `fee_refunds`, `fee_checkouts`, `suppliers`, `expense_categories`, `expenses` | Fee payments and their allocation, refunds, online checkouts, suppliers, expenses (Phase 11) | `schools`, `students`, `school_payment_methods`, `fee_invoices`, `academic_years`, `academic_terms`, `users` | Implemented |
| `2026_12_30_000003_create_inventory_tables` | `inventory_categories`, `inventory_items`, `inventory_purchases`, `inventory_purchase_items`, `inventory_sales`, `inventory_sale_items`, `inventory_stock_movements`, `finance_attachments` | Book and supplies store: items, purchases, sales, stock ledger; documents of expenses and purchases (Phase 11) | `schools`, `suppliers`, `expenses`, `students`, `fee_invoices`, `fee_payments`, `users` | Implemented |
| `2026_12_31_000001_add_refund_confirmation_and_purchase_expense_key` | `fee_refunds` (columns `channel`, `status`, `external_reference`, confirmation and cancellation columns; `refunded_on` nullable; unique `(school_id, external_reference)`), `inventory_purchases` (unique `expense_id`) | Refunds through the payment provider await confirmation; one expense per received purchase (Phase 11.1, additive) | `fee_refunds`, `inventory_purchases`, `users` | Implemented |
| `2027_01_01_000001_add_portal_links_and_notification_school` | `school_invitations` (columns `purpose`, `guardian_id`, `student_id` with composite FKs), `notifications` (column `school_id`, index `notifications_recipient_school_index`; backfill of school subscription alerts) | Portal invitations linked to a guardian or student record; notifications per school (Phase 12, additive) | `schools`, `guardians`, `students` | Implemented |
| `2027_01_01_000002_create_communication_tables` | `announcements`, `announcement_targets`, `announcement_recipients`, `notification_preferences`, `notification_deliveries`, `communication_templates` | Announcements and their audiences, member preferences, delivery log with dedupe key, school message templates (Phase 12) | `schools`, `users`, `school_classes`, `class_streams` | Implemented |
| `2027_01_02_000001_create_sms_messaging_tables` | `sms_providers`, `sms_batches`, `sms_messages`, `sms_delivery_events`; columns `sms_wallets.included_balance` (CHECK `0 ≤ included_balance ≤ balance`), `sms_wallet_transactions.included_credits` (back-filled for allowances), `addons.max_per_purchase` | SMS providers (encrypted credentials), bulk sends, messages with submission and delivery status, delivery reports; included and purchased credits (Phase 13, additive) | `schools`, `users`, `notification_deliveries`, `sms_wallets`, `sms_wallet_transactions`, `addons` | Implemented |
| `2027_01_02_000002_create_stored_files_table` | `stored_files` | One row per stored school file (disk, path hash, category, size, owner, uploader, deletion) for storage usage and quotas (Phase 13) | `schools`, `users` | Implemented |
| `2027_01_03_000001_add_user_agent_to_audit_logs` | `school_audit_logs`, `platform_audit_logs` (column `user_agent`), index `school_audit_logs (school_id, user_id, created_at)` | Browser of each audited action; person filter of the school activity log (Phase 14, additive) | — | Implemented |

## Designed, not yet migrated

All other tables in the [inventory](03-table-inventory.md) are designed only. Planned order of implementation follows the project phases:
authentication/authorization (`school_memberships`, roles and permissions, `user_profiles`, `login_histories`, `school_invitations`), then the module
phases for students, parents, staff, classes, attendance, finance, examinations, timetable, book inventory, communications, subscriptions, billing, add-ons/SMS and platform operations.

## Verify

```bash
php artisan migrate:status
php artisan migrate:fresh --seed      # local only, destroys data
php artisan test
```

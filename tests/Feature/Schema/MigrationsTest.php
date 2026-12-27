<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

// These tests run migration commands themselves, so they do not use RefreshDatabase.
afterEach(fn () => Artisan::call('migrate'));

it('creates every implemented table from a fresh database', function () {
    $this->artisan('migrate:fresh')->assertSuccessful();

    foreach (['schools', 'school_domains', 'school_profiles', 'school_settings', 'academic_years', 'academic_terms', 'users', 'sessions', 'school_memberships', 'school_invitations', 'roles', 'permissions', 'school_audit_logs', 'platform_audit_logs', 'notifications', 'support_tickets', 'support_ticket_messages', 'system_settings',
        // Phase 6: subscription engine.
        'subscription_plans', 'plan_features', 'addons', 'plan_addons', 'prices', 'school_subscriptions', 'subscription_billing_actions',
        'subscription_periods', 'subscription_changes', 'subscription_addons', 'subscription_events', 'sms_wallets', 'sms_wallet_transactions',
        // Phase 7: payments and billing.
        'invoices', 'payments', 'payment_attempts', 'receipts', 'refunds', 'payment_webhook_events',
        // Phase 8: onboarding and school configuration.
        'school_registrations', 'school_onboardings', 'grading_systems', 'grading_bands',
        // Phase 9: core school administration.
        'school_sequences', 'staff_members', 'staff_identities', 'school_classes', 'class_streams', 'subjects', 'class_subject',
        'teaching_assignments', 'students', 'guardians', 'guardian_student', 'student_enrolments', 'student_class_assignments',
        'student_notes', 'student_note_revisions', 'school_documents', 'data_imports', 'data_import_rows',
        // Phase 10: academic management.
        'school_calendar_events', 'promotion_batches', 'student_promotions', 'attendance_sessions', 'student_attendance',
        'staff_attendance', 'attendance_corrections', 'examination_types', 'examinations', 'assessment_components',
        'examination_papers', 'assessment_marks', 'assessment_mark_revisions', 'result_publications', 'examination_results',
        'report_cards', 'timetable_periods', 'timetable_rooms', 'timetable_entries',
        // Phase 11: school finance and the book and supplies store.
        'school_payment_methods', 'fee_categories', 'fee_structures', 'fee_structure_classes', 'student_fee_assignments',
        'discounts', 'scholarships', 'student_scholarships', 'fee_invoices', 'fee_invoice_items', 'fee_payments',
        'fee_payment_allocations', 'fee_refunds', 'fee_checkouts', 'suppliers', 'expense_categories', 'expenses',
        'inventory_categories', 'inventory_items', 'inventory_purchases', 'inventory_purchase_items', 'inventory_sales',
        'inventory_sale_items', 'inventory_stock_movements', 'finance_attachments',
        // Phase 12: portals and communication.
        'announcements', 'announcement_targets', 'announcement_recipients', 'notification_preferences',
        'notification_deliveries', 'communication_templates',
        // Phase 13: SMS messaging and storage usage.
        'sms_providers', 'sms_batches', 'sms_messages', 'sms_delivery_events', 'stored_files'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue("Missing table {$table}");
    }
});

it('does not create future-phase business tables', function () {
    // Subscriptions arrived in Phase 6 (as school_subscriptions), SaaS payments and invoices in Phase 7, student and
    // staff records in Phase 9 (students, staff_members, student_enrolments), and attendance, promotion, examinations,
    // results and timetables in Phase 10 under their own names (student_attendance, promotion_batches, examinations,
    // examination_results, timetable_entries ...). School fees, expenses and the store arrived in Phase 11
    // (fee_invoices, fee_payments, expenses, inventory_items ...), so the designed names they replaced must not appear
    // as competing tables: allocations, receipts and stock live in fee_payment_allocations, fee_payments and
    // inventory_items. Phase 12 keeps templates, delivery logs and notices in communication_templates,
    // notification_deliveries and the existing notifications table, so competing names must not appear either.
    // Phase 13 added SMS messaging as sms_messages (so that name moved to the implemented list above) next to the
    // Phase 6 wallet; competing SMS, upload and add-on purchase tables must not appear (the wallet is sms_wallets,
    // purchases are subscription_addons, storage usage is stored_files).
    foreach (['teachers', 'enrolments', 'subscriptions', 'attendances', 'attendance_records',
        'promotions', 'exams', 'marks', 'results', 'timetables',
        'payment_allocations', 'payment_receipts', 'fee_receipts', 'books', 'book_categories', 'book_stock',
        'book_stock_movements', 'book_purchases', 'book_sales',
        'message_templates', 'notification_templates', 'email_templates', 'email_logs', 'notification_logs', 'messages',
        'sms_logs', 'sms_credits', 'sms_transactions', 'sms_recipients', 'sms_webhooks', 'storage_usages', 'file_uploads',
        'uploads', 'media', 'addon_purchases'] as $table) {
        expect(Schema::hasTable($table))->toBeFalse("Unexpected table {$table}");
    }
});

it('never creates library management tables', function () {
    foreach (['library_members', 'library_loans', 'book_loans', 'book_lendings', 'library_reservations', 'libraries',
        'library_books', 'book_borrowings', 'book_returns', 'book_reservations', 'library_fines'] as $table) {
        expect(Schema::hasTable($table))->toBeFalse("Unexpected table {$table}");
    }
});

it('can roll back every migration and run them all again', function () {
    $this->artisan('migrate:rollback', ['--step' => 200])->assertSuccessful();

    expect(Schema::hasTable('schools'))->toBeFalse()
        ->and(Schema::hasTable('support_tickets'))->toBeFalse()
        ->and(Schema::hasTable('roles'))->toBeFalse()
        ->and(Schema::hasTable('school_subscriptions'))->toBeFalse()
        ->and(Schema::hasTable('sms_wallet_transactions'))->toBeFalse()
        ->and(Schema::hasTable('payments'))->toBeFalse()
        ->and(Schema::hasTable('payment_webhook_events'))->toBeFalse()
        ->and(Schema::hasTable('grading_bands'))->toBeFalse()
        ->and(Schema::hasTable('school_onboardings'))->toBeFalse()
        ->and(Schema::hasTable('students'))->toBeFalse()
        ->and(Schema::hasTable('staff_members'))->toBeFalse()
        ->and(Schema::hasTable('examinations'))->toBeFalse()
        ->and(Schema::hasTable('timetable_entries'))->toBeFalse()
        ->and(Schema::hasTable('fee_invoices'))->toBeFalse()
        ->and(Schema::hasTable('inventory_stock_movements'))->toBeFalse()
        ->and(Schema::hasTable('announcements'))->toBeFalse()
        ->and(Schema::hasTable('notification_deliveries'))->toBeFalse()
        ->and(Schema::hasTable('sms_messages'))->toBeFalse()
        ->and(Schema::hasTable('stored_files'))->toBeFalse();

    $this->artisan('migrate')->assertSuccessful();

    expect(Schema::hasTable('academic_terms'))->toBeTrue()
        ->and(Schema::hasTable('system_settings'))->toBeTrue()
        ->and(Schema::hasTable('notifications'))->toBeTrue()
        ->and(Schema::hasTable('subscription_events'))->toBeTrue()
        ->and(Schema::hasTable('receipts'))->toBeTrue()
        ->and(Schema::hasTable('grading_bands'))->toBeTrue()
        ->and(Schema::hasTable('data_import_rows'))->toBeTrue()
        ->and(Schema::hasTable('report_cards'))->toBeTrue()
        ->and(Schema::hasColumn('teaching_assignments', 'ended_on'))->toBeTrue()
        ->and(Schema::hasTable('fee_payment_allocations'))->toBeTrue()
        ->and(Schema::hasTable('inventory_stock_movements'))->toBeTrue()
        ->and(Schema::hasTable('communication_templates'))->toBeTrue()
        ->and(Schema::hasColumn('notifications', 'school_id'))->toBeTrue()
        ->and(Schema::hasColumn('school_invitations', 'purpose'))->toBeTrue()
        // Phase 13.
        ->and(Schema::hasTable('sms_delivery_events'))->toBeTrue()
        ->and(Schema::hasTable('stored_files'))->toBeTrue()
        ->and(Schema::hasColumn('sms_wallets', 'included_balance'))->toBeTrue()
        ->and(Schema::hasColumn('addons', 'max_per_purchase'))->toBeTrue()
        // Phase 14.
        ->and(Schema::hasColumn('school_audit_logs', 'user_agent'))->toBeTrue()
        ->and(Schema::hasColumn('platform_audit_logs', 'user_agent'))->toBeTrue();
});

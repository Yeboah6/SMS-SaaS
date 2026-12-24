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
        'report_cards', 'timetable_periods', 'timetable_rooms', 'timetable_entries'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue("Missing table {$table}");
    }
});

it('does not create future-phase business tables', function () {
    // Subscriptions arrived in Phase 6 (as school_subscriptions), SaaS payments and invoices in Phase 7, student and
    // staff records in Phase 9 (students, staff_members, student_enrolments), and attendance, promotion, examinations,
    // results and timetables in Phase 10 under their own names (student_attendance, promotion_batches, examinations,
    // examination_results, timetable_entries ...). School fees and expenses belong to later phases.
    foreach (['teachers', 'enrolments', 'fee_invoices', 'fee_payments', 'subscriptions', 'attendances', 'attendance_records',
        'promotions', 'exams', 'marks', 'results', 'timetables', 'expenses'] as $table) {
        expect(Schema::hasTable($table))->toBeFalse("Unexpected table {$table}");
    }
});

it('never creates library management tables', function () {
    foreach (['library_members', 'library_loans', 'book_loans', 'book_lendings', 'library_reservations', 'libraries'] as $table) {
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
        ->and(Schema::hasTable('timetable_entries'))->toBeFalse();

    $this->artisan('migrate')->assertSuccessful();

    expect(Schema::hasTable('academic_terms'))->toBeTrue()
        ->and(Schema::hasTable('system_settings'))->toBeTrue()
        ->and(Schema::hasTable('notifications'))->toBeTrue()
        ->and(Schema::hasTable('subscription_events'))->toBeTrue()
        ->and(Schema::hasTable('receipts'))->toBeTrue()
        ->and(Schema::hasTable('grading_bands'))->toBeTrue()
        ->and(Schema::hasTable('data_import_rows'))->toBeTrue()
        ->and(Schema::hasTable('report_cards'))->toBeTrue()
        ->and(Schema::hasColumn('teaching_assignments', 'ended_on'))->toBeTrue();
});

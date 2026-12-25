<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 11: school fees — payment methods, fee categories and structures, optional-fee assignments, discounts,
 * scholarships and student invoices. These are the school's own money records and have nothing to do with the
 * Phase 7 SaaS billing tables (invoices, payments, receipts). Composite foreign keys keep every row inside one
 * school; nothing cascades on delete, so financial history cannot be removed by accident.
 */
return new class extends Migration
{
    public function up(): void
    {
        // How a school receives (and pays out) money. The type drives behaviour; the name is the school's own label.
        Schema::create('school_payment_methods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('name', 60);
            // cash | mobile_money | bank_transfer | cheque | online | other
            $table->string('type', 20);
            $table->boolean('requires_reference')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['school_id', 'name']);
            $table->unique(['id', 'school_id']);
        });

        Schema::create('fee_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->string('code', 20)->nullable();
            $table->string('description', 500)->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();

            $table->unique(['school_id', 'name']);
            $table->unique(['school_id', 'code']);
            $table->unique(['id', 'school_id']);
        });

        // What is charged for a category in an academic year: termly (every term, or one term), annual or one-time.
        Schema::create('fee_structures', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('fee_category_id');
            $table->unsignedBigInteger('academic_year_id');
            // Only for termly fees: limits the fee to that term. Null on a termly fee means every term of the year.
            $table->unsignedBigInteger('academic_term_id')->nullable();
            $table->string('name', 150);
            $table->string('description', 500)->nullable();
            $table->char('currency', 3);
            $table->decimal('amount', 14, 2);
            // termly | annual | one_time
            $table->string('frequency', 20);
            $table->boolean('is_mandatory')->default(true);
            $table->boolean('applies_to_all_classes')->default(false);
            // A fixed due date, or a number of days after the invoice date.
            $table->date('due_date')->nullable();
            $table->unsignedSmallInteger('due_days')->nullable();
            // draft | active | inactive
            $table->string('status', 20)->default('draft');
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('deactivated_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'academic_year_id', 'status']);
            $table->foreign(['fee_category_id', 'school_id'])->references(['id', 'school_id'])->on('fee_categories')->restrictOnDelete();
            $table->foreign(['academic_year_id', 'school_id'])->references(['id', 'school_id'])->on('academic_years')->restrictOnDelete();
            $table->foreign(['academic_term_id', 'school_id'])->references(['id', 'school_id'])->on('academic_terms')->restrictOnDelete();
        });

        Schema::create('fee_structure_classes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('fee_structure_id');
            $table->unsignedBigInteger('school_class_id');
            $table->timestamps();

            $table->unique(['fee_structure_id', 'school_class_id']);
            $table->index(['school_id', 'school_class_id']);
            $table->foreign(['fee_structure_id', 'school_id'])->references(['id', 'school_id'])->on('fee_structures')->restrictOnDelete();
            $table->foreign(['school_class_id', 'school_id'])->references(['id', 'school_id'])->on('school_classes')->restrictOnDelete();
        });

        // Students who take an optional fee (mandatory fees go to every student of the structure's classes).
        Schema::create('student_fee_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('fee_structure_id');
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['student_id', 'fee_structure_id']);
            $table->index(['school_id', 'fee_structure_id']);
            $table->foreign(['student_id', 'school_id'])->references(['id', 'school_id'])->on('students')->restrictOnDelete();
            $table->foreign(['fee_structure_id', 'school_id'])->references(['id', 'school_id'])->on('fee_structures')->restrictOnDelete();
        });

        // A reduction for one student or one class, for an academic year (or one term), optionally one fee category.
        Schema::create('discounts', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('name', 150);
            // fixed | percentage
            $table->string('discount_type', 20);
            $table->decimal('value', 14, 2);
            $table->unsignedBigInteger('student_id')->nullable();
            $table->unsignedBigInteger('school_class_id')->nullable();
            $table->unsignedBigInteger('fee_category_id')->nullable();
            $table->unsignedBigInteger('academic_year_id');
            $table->unsignedBigInteger('academic_term_id')->nullable();
            $table->string('reason', 500);
            // pending | approved | rejected | revoked
            $table->string('status', 20)->default('pending');
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestamps();

            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'status', 'academic_year_id']);
            $table->foreign(['student_id', 'school_id'])->references(['id', 'school_id'])->on('students')->restrictOnDelete();
            $table->foreign(['school_class_id', 'school_id'])->references(['id', 'school_id'])->on('school_classes')->restrictOnDelete();
            $table->foreign(['fee_category_id', 'school_id'])->references(['id', 'school_id'])->on('fee_categories')->restrictOnDelete();
            $table->foreign(['academic_year_id', 'school_id'])->references(['id', 'school_id'])->on('academic_years')->restrictOnDelete();
            $table->foreign(['academic_term_id', 'school_id'])->references(['id', 'school_id'])->on('academic_terms')->restrictOnDelete();
        });

        // A scholarship scheme (who funds it and what it covers); students receive awards of it.
        Schema::create('scholarships', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('name', 150);
            $table->string('sponsor', 150)->nullable();
            // fixed | percentage
            $table->string('coverage_type', 20);
            $table->decimal('value', 14, 2);
            $table->unsignedBigInteger('fee_category_id')->nullable();
            $table->string('description', 500)->nullable();
            $table->string('status', 20)->default('active');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['school_id', 'name']);
            $table->unique(['id', 'school_id']);
            $table->foreign(['fee_category_id', 'school_id'])->references(['id', 'school_id'])->on('fee_categories')->restrictOnDelete();
        });

        Schema::create('student_scholarships', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('scholarship_id');
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('academic_year_id');
            $table->unsignedBigInteger('academic_term_id')->nullable();
            $table->string('reason', 500);
            // pending | approved | rejected | revoked
            $table->string('status', 20)->default('pending');
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestamps();

            // One open (pending or approved) award of a scholarship per student and period.
            $table->string('open_award_key', 80)->nullable()->virtualAs(
                "IF(status IN ('pending', 'approved'), CONCAT(scholarship_id, '-', student_id, '-', academic_year_id, '-', IFNULL(academic_term_id, 0)), NULL)"
            );
            $table->unique('open_award_key');
            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'status', 'academic_year_id']);
            $table->foreign(['scholarship_id', 'school_id'])->references(['id', 'school_id'])->on('scholarships')->restrictOnDelete();
            $table->foreign(['student_id', 'school_id'])->references(['id', 'school_id'])->on('students')->restrictOnDelete();
            $table->foreign(['academic_year_id', 'school_id'])->references(['id', 'school_id'])->on('academic_years')->restrictOnDelete();
            $table->foreign(['academic_term_id', 'school_id'])->references(['id', 'school_id'])->on('academic_terms')->restrictOnDelete();
        });

        // An invoice the school issues to a student (never a SaaS invoice). The class is recorded as it was at issue.
        Schema::create('fee_invoices', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('number', 40);
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('academic_year_id')->nullable();
            $table->unsignedBigInteger('academic_term_id')->nullable();
            $table->unsignedBigInteger('school_class_id')->nullable();
            $table->unsignedBigInteger('class_stream_id')->nullable();
            // fees (from fee structures) | additional (authorised extra charges) | sale (inventory sale)
            $table->string('kind', 20)->default('fees');
            // issued | partially_paid | paid | cancelled (overdue is derived from the due date)
            $table->string('status', 20)->default('issued');
            $table->char('currency', 3);
            $table->decimal('subtotal', 14, 2);
            $table->decimal('reductions_total', 14, 2)->default(0);
            $table->decimal('total', 14, 2);
            $table->decimal('amount_paid', 14, 2)->default(0);
            $table->date('issue_date');
            $table->date('due_date');
            $table->string('notes', 500)->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancellation_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['school_id', 'number']);
            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'status', 'due_date']);
            $table->index(['school_id', 'student_id']);
            $table->index(['school_id', 'academic_term_id']);
            $table->index(['school_id', 'issue_date']);
            $table->foreign(['student_id', 'school_id'])->references(['id', 'school_id'])->on('students')->restrictOnDelete();
            $table->foreign(['academic_year_id', 'school_id'])->references(['id', 'school_id'])->on('academic_years')->restrictOnDelete();
            $table->foreign(['academic_term_id', 'school_id'])->references(['id', 'school_id'])->on('academic_terms')->restrictOnDelete();
            $table->foreign(['school_class_id', 'school_id'])->references(['id', 'school_id'])->on('school_classes')->restrictOnDelete();
            $table->foreign(['class_stream_id', 'school_class_id'])->references(['id', 'school_class_id'])->on('class_streams')->restrictOnDelete();
        });

        // Lines of an invoice. Discounts and scholarships are negative lines pointing at the fee line they reduce.
        Schema::create('fee_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('fee_invoice_id');
            // fee | charge | item | discount | scholarship
            $table->string('kind', 20);
            $table->unsignedBigInteger('fee_structure_id')->nullable();
            $table->unsignedBigInteger('fee_category_id')->nullable();
            $table->unsignedBigInteger('discount_id')->nullable();
            $table->unsignedBigInteger('student_scholarship_id')->nullable();
            $table->unsignedBigInteger('applies_to_item_id')->nullable();
            $table->string('description');
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('unit_amount', 14, 2);
            // Signed: negative for discount and scholarship lines.
            $table->decimal('amount', 14, 2);
            $table->boolean('is_mandatory')->default(true);
            // Student, fee structure and billing period while the invoice is not cancelled: one bill per period.
            $table->string('billing_key', 120)->nullable();
            $table->timestamps();

            $table->unique(['school_id', 'billing_key']);
            $table->index(['school_id', 'fee_invoice_id']);
            $table->index(['school_id', 'kind']);
            $table->foreign(['fee_invoice_id', 'school_id'])->references(['id', 'school_id'])->on('fee_invoices')->restrictOnDelete();
            $table->foreign(['fee_structure_id', 'school_id'])->references(['id', 'school_id'])->on('fee_structures')->restrictOnDelete();
            $table->foreign(['fee_category_id', 'school_id'])->references(['id', 'school_id'])->on('fee_categories')->restrictOnDelete();
            $table->foreign(['discount_id', 'school_id'])->references(['id', 'school_id'])->on('discounts')->restrictOnDelete();
            $table->foreign(['student_scholarship_id', 'school_id'])->references(['id', 'school_id'])->on('student_scholarships')->restrictOnDelete();
            $table->foreign('applies_to_item_id')->references('id')->on('fee_invoice_items')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_invoice_items');
        Schema::dropIfExists('fee_invoices');
        Schema::dropIfExists('student_scholarships');
        Schema::dropIfExists('scholarships');
        Schema::dropIfExists('discounts');
        Schema::dropIfExists('student_fee_assignments');
        Schema::dropIfExists('fee_structure_classes');
        Schema::dropIfExists('fee_structures');
        Schema::dropIfExists('fee_categories');
        Schema::dropIfExists('school_payment_methods');
    }
};

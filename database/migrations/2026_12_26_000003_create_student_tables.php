<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 9: students, their guardians, enrolments and class history, notes, documents and import history.
 *
 * A student record is permanent; enrolments are per academic year and are ended, never deleted. Only an enrolment with
 * status `active` counts towards the subscription's student capacity, and a student can have at most one of those.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('students', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            // A future student portal account. Never linked automatically.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('admission_number', 40);
            $table->string('first_name', 60);
            $table->string('middle_name', 60)->nullable();
            $table->string('last_name', 60);
            $table->string('preferred_name', 60)->nullable();
            $table->date('date_of_birth')->nullable();
            $table->string('gender', 20);
            $table->string('nationality', 60)->nullable();
            $table->string('place_of_birth', 100)->nullable();
            $table->string('photo_path')->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('email')->nullable();
            $table->string('address_line')->nullable();
            $table->string('city', 100)->nullable();
            $table->string('region', 100)->nullable();
            $table->char('country', 2)->default('GH');
            $table->string('postal_address')->nullable();
            $table->date('admission_date')->nullable();
            $table->string('admission_source', 30)->nullable();
            $table->unsignedBigInteger('admission_academic_year_id')->nullable();
            $table->string('previous_school', 150)->nullable();
            $table->string('category', 60)->nullable();
            $table->string('status', 20)->default('applicant');
            $table->timestamp('status_changed_at')->nullable();
            // Sensitive: encrypted at rest and only shown to holders of students.view_sensitive.
            $table->text('medical_information')->nullable();
            $table->text('support_needs')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['school_id', 'admission_number']);
            $table->unique(['school_id', 'user_id']);
            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'status']);
            $table->index(['school_id', 'last_name', 'first_name']);
            $table->foreign(['admission_academic_year_id', 'school_id'])->references(['id', 'school_id'])->on('academic_years')->restrictOnDelete();
        });

        Schema::create('guardians', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            // Reserved for the parent portal. Never linked by an unverified email or phone number.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('first_name', 60);
            $table->string('middle_name', 60)->nullable();
            $table->string('last_name', 60);
            $table->string('gender', 20)->nullable();
            $table->string('phone', 32);
            $table->string('alternative_phone', 32)->nullable();
            $table->string('email')->nullable();
            $table->string('address_line')->nullable();
            $table->string('city', 100)->nullable();
            $table->string('occupation', 100)->nullable();
            $table->string('preferred_contact_method', 20)->default('phone');
            $table->string('photo_path')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['school_id', 'user_id']);
            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'phone']);
            $table->index(['school_id', 'email']);
            $table->index(['school_id', 'last_name', 'first_name']);
        });

        Schema::create('guardian_student', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('guardian_id');
            $table->unsignedBigInteger('student_id');
            $table->string('relationship', 40);
            $table->boolean('is_primary')->default(false);
            $table->boolean('is_emergency_contact')->default(false);
            $table->boolean('can_pickup')->default(false);
            $table->boolean('receives_academic')->default(true);
            $table->boolean('receives_financial')->default(false);
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            // At most one primary contact per student.
            $table->unsignedBigInteger('primary_student_id')->nullable()->virtualAs('IF(is_primary = 1, student_id, NULL)');
            $table->unique('primary_student_id');
            $table->unique(['guardian_id', 'student_id']);
            $table->index(['student_id']);
            $table->foreign(['guardian_id', 'school_id'])->references(['id', 'school_id'])->on('guardians')->restrictOnDelete();
            $table->foreign(['student_id', 'school_id'])->references(['id', 'school_id'])->on('students')->restrictOnDelete();
        });

        Schema::create('student_enrolments', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('academic_year_id');
            // Current class and stream of this enrolment (history in student_class_assignments).
            $table->unsignedBigInteger('school_class_id');
            $table->unsignedBigInteger('class_stream_id')->nullable();
            $table->string('status', 20)->default('active');
            $table->date('enrolled_on');
            $table->date('ended_on')->nullable();
            $table->string('end_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('ended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // At most one active enrolment per student: the capacity count can never double-count a student.
            $table->unsignedBigInteger('active_student_id')->nullable()->virtualAs("IF(status = 'active', student_id, NULL)");
            $table->unique('active_student_id');
            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'status']);
            $table->index(['school_id', 'academic_year_id', 'school_class_id'], 'student_enrolments_year_class_index');
            $table->index(['student_id', 'enrolled_on']);
            $table->foreign(['student_id', 'school_id'])->references(['id', 'school_id'])->on('students')->restrictOnDelete();
            $table->foreign(['academic_year_id', 'school_id'])->references(['id', 'school_id'])->on('academic_years')->restrictOnDelete();
            $table->foreign(['school_class_id', 'school_id'])->references(['id', 'school_id'])->on('school_classes')->restrictOnDelete();
            $table->foreign(['class_stream_id', 'school_class_id'])->references(['id', 'school_class_id'])->on('class_streams')->restrictOnDelete();
        });

        Schema::create('student_class_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('student_enrolment_id');
            $table->unsignedBigInteger('school_class_id');
            $table->unsignedBigInteger('class_stream_id')->nullable();
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->string('reason')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // One open (current) assignment per enrolment.
            $table->unsignedBigInteger('current_enrolment_id')->nullable()->virtualAs('IF(effective_to IS NULL, student_enrolment_id, NULL)');
            $table->unique('current_enrolment_id');
            $table->index(['student_enrolment_id', 'effective_from'], 'student_class_assignments_history_index');
            $table->foreign(['student_enrolment_id', 'school_id'])->references(['id', 'school_id'])->on('student_enrolments')->restrictOnDelete();
            $table->foreign(['school_class_id', 'school_id'])->references(['id', 'school_id'])->on('school_classes')->restrictOnDelete();
            $table->foreign(['class_stream_id', 'school_class_id'], 'student_class_assignments_stream_foreign')->references(['id', 'school_class_id'])->on('class_streams')->restrictOnDelete();
        });

        Schema::create('student_notes', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('student_id');
            $table->string('title', 150);
            // Encrypted at rest.
            $table->text('body');
            $table->string('category', 30);
            $table->string('visibility', 20);
            $table->date('follow_up_on')->nullable();
            $table->string('attachment_path')->nullable();
            $table->string('attachment_name')->nullable();
            $table->string('attachment_mime', 100)->nullable();
            $table->unsignedBigInteger('attachment_size')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'student_id', 'visibility']);
            $table->foreign(['student_id', 'school_id'])->references(['id', 'school_id'])->on('students')->restrictOnDelete();
        });

        // The previous version of a note each time it is edited, so changes never silently replace history.
        Schema::create('student_note_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('student_note_id');
            $table->string('title', 150);
            $table->text('body');
            $table->string('category', 30);
            $table->string('visibility', 20);
            $table->foreignId('edited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');

            $table->foreign(['student_note_id', 'school_id'])->references(['id', 'school_id'])->on('student_notes')->restrictOnDelete();
        });

        // Documents of a student or of a staff member (exactly one). Files live on the private school disk.
        Schema::create('school_documents', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('student_id')->nullable();
            $table->unsignedBigInteger('staff_member_id')->nullable();
            $table->string('type', 40);
            $table->string('title', 150);
            $table->string('path');
            $table->string('original_name');
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size');
            $table->char('sha256', 64);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['school_id', 'student_id']);
            $table->index(['school_id', 'staff_member_id']);
            $table->foreign(['student_id', 'school_id'])->references(['id', 'school_id'])->on('students')->restrictOnDelete();
            $table->foreign(['staff_member_id', 'school_id'])->references(['id', 'school_id'])->on('staff_members')->restrictOnDelete();
        });

        Schema::create('data_imports', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('type', 30);
            $table->string('format', 10);
            $table->string('status', 20);
            $table->string('original_name');
            $table->string('path');
            $table->json('options')->nullable();
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('valid_rows')->default(0);
            $table->unsignedInteger('invalid_rows')->default(0);
            $table->unsignedInteger('duplicate_rows')->default(0);
            $table->unsignedInteger('imported_rows')->default(0);
            $table->string('error', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'type', 'created_at']);
        });

        Schema::create('data_import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('data_import_id');
            $table->unsignedInteger('row_number');
            // The row as read from the file: personal data, so encrypted at rest.
            $table->text('payload');
            $table->string('status', 20);
            $table->json('errors')->nullable();
            $table->unsignedBigInteger('record_id')->nullable();
            $table->timestamps();

            $table->unique(['data_import_id', 'row_number']);
            $table->index(['data_import_id', 'status']);
            $table->foreign(['data_import_id', 'school_id'])->references(['id', 'school_id'])->on('data_imports')->restrictOnDelete();
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE school_documents ADD CONSTRAINT school_documents_owner_check CHECK ((student_id IS NULL) <> (staff_member_id IS NULL))');
            DB::statement('ALTER TABLE student_enrolments ADD CONSTRAINT student_enrolments_dates_check CHECK (ended_on IS NULL OR ended_on >= enrolled_on)');
            DB::statement('ALTER TABLE student_class_assignments ADD CONSTRAINT student_class_assignments_dates_check CHECK (effective_to IS NULL OR effective_to >= effective_from)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('data_import_rows');
        Schema::dropIfExists('data_imports');
        Schema::dropIfExists('school_documents');
        Schema::dropIfExists('student_note_revisions');
        Schema::dropIfExists('student_notes');
        Schema::dropIfExists('student_class_assignments');
        Schema::dropIfExists('student_enrolments');
        Schema::dropIfExists('guardian_student');
        Schema::dropIfExists('guardians');
        Schema::dropIfExists('students');
    }
};

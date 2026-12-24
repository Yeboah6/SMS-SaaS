<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10: promotion history, and student and staff attendance with their corrections. Composite foreign keys keep
 * every row inside one school; nothing cascades on delete, so academic history cannot be removed by accident.
 */
return new class extends Migration
{
    public function up(): void
    {
        // One promotion run (bulk or a single student), with its outcome counts and the students left out.
        Schema::create('promotion_batches', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('from_academic_year_id');
            $table->unsignedBigInteger('to_academic_year_id');
            $table->unsignedBigInteger('from_school_class_id')->nullable();
            $table->unsignedInteger('promoted_count')->default(0);
            $table->unsignedInteger('repeated_count')->default(0);
            $table->unsignedInteger('graduated_count')->default(0);
            $table->unsignedInteger('excluded_count')->default(0);
            // Students who were left out, with the reason shown in the preview (names are not personal data beyond the school).
            $table->json('exclusions')->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('performed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('performed_at');
            $table->timestamps();

            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'performed_at']);
            $table->foreign(['from_academic_year_id', 'school_id'])->references(['id', 'school_id'])->on('academic_years')->restrictOnDelete();
            $table->foreign(['to_academic_year_id', 'school_id'])->references(['id', 'school_id'])->on('academic_years')->restrictOnDelete();
            $table->foreign(['from_school_class_id', 'school_id'])->references(['id', 'school_id'])->on('school_classes')->restrictOnDelete();
        });

        // A student's progression from one enrolment to the next. The previous enrolment is ended, never changed otherwise.
        Schema::create('student_promotions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('promotion_batch_id');
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('from_enrolment_id');
            // Null when the student graduated (no next enrolment).
            $table->unsignedBigInteger('to_enrolment_id')->nullable();
            $table->string('decision', 20);
            $table->unsignedBigInteger('from_school_class_id');
            $table->unsignedBigInteger('from_class_stream_id')->nullable();
            $table->unsignedBigInteger('to_school_class_id')->nullable();
            $table->unsignedBigInteger('to_class_stream_id')->nullable();
            $table->string('reason')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // An enrolment is progressed once; this also stops a student being promoted twice from the same year.
            $table->unique('from_enrolment_id');
            $table->unique('to_enrolment_id');
            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'student_id']);
            $table->foreign(['promotion_batch_id', 'school_id'])->references(['id', 'school_id'])->on('promotion_batches')->restrictOnDelete();
            $table->foreign(['student_id', 'school_id'])->references(['id', 'school_id'])->on('students')->restrictOnDelete();
            $table->foreign(['from_enrolment_id', 'school_id'])->references(['id', 'school_id'])->on('student_enrolments')->restrictOnDelete();
            $table->foreign(['to_enrolment_id', 'school_id'])->references(['id', 'school_id'])->on('student_enrolments')->restrictOnDelete();
            $table->foreign(['from_school_class_id', 'school_id'])->references(['id', 'school_id'])->on('school_classes')->restrictOnDelete();
            $table->foreign(['to_school_class_id', 'school_id'])->references(['id', 'school_id'])->on('school_classes')->restrictOnDelete();
            $table->foreign(['from_class_stream_id', 'from_school_class_id'], 'student_promotions_from_stream_foreign')->references(['id', 'school_class_id'])->on('class_streams')->restrictOnDelete();
            $table->foreign(['to_class_stream_id', 'to_school_class_id'], 'student_promotions_to_stream_foreign')->references(['id', 'school_class_id'])->on('class_streams')->restrictOnDelete();
        });

        // One register: a class (or one of its streams) on one school day.
        Schema::create('attendance_sessions', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('academic_year_id');
            $table->unsignedBigInteger('academic_term_id');
            $table->unsignedBigInteger('school_class_id');
            $table->unsignedBigInteger('class_stream_id')->nullable();
            $table->date('session_date');
            $table->foreignId('taken_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('taken_at')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unsignedBigInteger('stream_key')->virtualAs('IFNULL(class_stream_id, 0)');
            $table->unique(['school_class_id', 'stream_key', 'session_date'], 'attendance_sessions_register_unique');
            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'session_date']);
            $table->index(['school_id', 'academic_term_id', 'school_class_id'], 'attendance_sessions_term_class_index');
            $table->foreign(['academic_year_id', 'school_id'])->references(['id', 'school_id'])->on('academic_years')->restrictOnDelete();
            $table->foreign(['academic_term_id', 'school_id'])->references(['id', 'school_id'])->on('academic_terms')->restrictOnDelete();
            $table->foreign(['school_class_id', 'school_id'])->references(['id', 'school_id'])->on('school_classes')->restrictOnDelete();
            $table->foreign(['class_stream_id', 'school_class_id'], 'attendance_sessions_stream_foreign')->references(['id', 'school_class_id'])->on('class_streams')->restrictOnDelete();
        });

        Schema::create('student_attendance', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('student_enrolment_id');
            $table->string('status', 20);
            $table->string('remarks')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // One mark per student per register.
            $table->unique(['attendance_session_id', 'student_id']);
            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'student_id']);
            $table->foreign(['attendance_session_id', 'school_id'])->references(['id', 'school_id'])->on('attendance_sessions')->restrictOnDelete();
            $table->foreign(['student_id', 'school_id'])->references(['id', 'school_id'])->on('students')->restrictOnDelete();
            $table->foreign(['student_enrolment_id', 'school_id'])->references(['id', 'school_id'])->on('student_enrolments')->restrictOnDelete();
        });

        Schema::create('staff_attendance', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('staff_member_id');
            $table->date('attendance_date');
            $table->string('status', 20);
            $table->time('arrived_at')->nullable();
            $table->time('departed_at')->nullable();
            $table->string('remarks')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // One entry per staff member per day.
            $table->unique(['staff_member_id', 'attendance_date']);
            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'attendance_date']);
            $table->foreign(['staff_member_id', 'school_id'])->references(['id', 'school_id'])->on('staff_members')->restrictOnDelete();
        });

        // Every change to a recorded mark, with the reason and who made it. Exactly one of the two marks is set.
        Schema::create('attendance_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('student_attendance_id')->nullable();
            $table->unsignedBigInteger('staff_attendance_id')->nullable();
            $table->string('old_status', 20);
            $table->string('new_status', 20);
            $table->string('reason', 500);
            $table->foreignId('corrected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');

            $table->index(['school_id', 'created_at']);
            $table->foreign(['student_attendance_id', 'school_id'])->references(['id', 'school_id'])->on('student_attendance')->restrictOnDelete();
            $table->foreign(['staff_attendance_id', 'school_id'])->references(['id', 'school_id'])->on('staff_attendance')->restrictOnDelete();
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE attendance_corrections ADD CONSTRAINT attendance_corrections_target_check CHECK ((student_attendance_id IS NULL) <> (staff_attendance_id IS NULL))');
            DB::statement('ALTER TABLE staff_attendance ADD CONSTRAINT staff_attendance_times_check CHECK (arrived_at IS NULL OR departed_at IS NULL OR departed_at >= arrived_at)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_corrections');
        Schema::dropIfExists('staff_attendance');
        Schema::dropIfExists('student_attendance');
        Schema::dropIfExists('attendance_sessions');
        Schema::dropIfExists('student_promotions');
        Schema::dropIfExists('promotion_batches');
    }
};

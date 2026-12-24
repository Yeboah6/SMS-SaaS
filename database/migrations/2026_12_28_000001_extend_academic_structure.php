<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10: grade points on grading bands, history and streams for teaching assignments, and school calendar events.
 * Additive: existing rows stay valid (new columns are nullable), nothing cascades on delete.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grading_bands', function (Blueprint $table) {
            // Optional: only schools that use grade points fill it in.
            $table->decimal('grade_point', 4, 2)->nullable()->after('remark');
        });

        Schema::table('teaching_assignments', function (Blueprint $table) {
            $table->unsignedBigInteger('class_stream_id')->nullable()->after('school_class_id');
            $table->date('starts_on')->nullable()->after('subject_id');
            // Ended assignments are kept as history; only open ones (ended_on null) are current.
            $table->date('ended_on')->nullable()->after('starts_on');
            $table->string('end_reason')->nullable()->after('ended_on');
            $table->foreignId('created_by')->nullable()->after('end_reason')->constrained('users')->nullOnDelete();
            $table->foreignId('ended_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();

            $table->unsignedBigInteger('stream_key')->virtualAs('IFNULL(class_stream_id, 0)');
            // 1 while open, NULL once ended: the unique index below only constrains open assignments.
            $table->unsignedTinyInteger('open_key')->nullable()->virtualAs('IF(ended_on IS NULL, 1, NULL)');

            $table->unique(['staff_member_id', 'school_class_id', 'stream_key', 'subject_key', 'open_key'], 'teaching_assignments_open_unique');
            $table->foreign(['class_stream_id', 'school_class_id'], 'teaching_assignments_stream_foreign')->references(['id', 'school_class_id'])->on('class_streams')->restrictOnDelete();
        });

        Schema::table('teaching_assignments', function (Blueprint $table) {
            $table->dropUnique('teaching_assignments_unique');
        });

        Schema::create('school_calendar_events', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            // The academic year the event falls in, when there is one (set by the server from the dates).
            $table->unsignedBigInteger('academic_year_id')->nullable();
            $table->string('title', 150);
            $table->string('event_type', 30);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->boolean('is_school_closed')->default(false);
            $table->string('description', 1000)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'starts_on', 'ends_on']);
            $table->foreign(['academic_year_id', 'school_id'])->references(['id', 'school_id'])->on('academic_years')->restrictOnDelete();
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE school_calendar_events ADD CONSTRAINT school_calendar_events_dates_check CHECK (ends_on >= starts_on)');
            DB::statement('ALTER TABLE teaching_assignments ADD CONSTRAINT teaching_assignments_dates_check CHECK (ended_on IS NULL OR starts_on IS NULL OR ended_on >= starts_on)');
            DB::statement('ALTER TABLE grading_bands ADD CONSTRAINT grading_bands_point_check CHECK (grade_point IS NULL OR grade_point >= 0)');
        }
    }

    public function down(): void
    {
        // DROP CONSTRAINT works on MariaDB and on MySQL 8.0.19+ (DROP CHECK is MySQL only). The checks go first so a
        // failure stops the rollback before anything is dropped.
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE teaching_assignments DROP CONSTRAINT teaching_assignments_dates_check');
            DB::statement('ALTER TABLE grading_bands DROP CONSTRAINT grading_bands_point_check');
        }

        Schema::dropIfExists('school_calendar_events');

        // Ended rows would break the old unique key: they are history only, so they go with the columns.
        DB::table('teaching_assignments')->whereNotNull('ended_on')->delete();

        Schema::table('teaching_assignments', function (Blueprint $table) {
            $table->unique(['staff_member_id', 'school_class_id', 'subject_key'], 'teaching_assignments_unique');
        });

        Schema::table('teaching_assignments', function (Blueprint $table) {
            $table->dropForeign('teaching_assignments_stream_foreign');
            $table->dropForeign(['created_by']);
            $table->dropForeign(['ended_by']);
            $table->dropUnique('teaching_assignments_open_unique');
            $table->dropColumn(['open_key', 'stream_key', 'class_stream_id', 'starts_on', 'ended_on', 'end_reason', 'created_by', 'ended_by']);
        });

        Schema::table('grading_bands', function (Blueprint $table) {
            $table->dropColumn('grade_point');
        });
    }
};

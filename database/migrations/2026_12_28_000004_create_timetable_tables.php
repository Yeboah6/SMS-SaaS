<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10: the timetable. Periods are the time slots of a school day (breaks included); a lesson takes one slot (a
 * school day and a period) of a term. Unique keys make a double-booked teacher, room or class impossible even under
 * concurrent saves; the service also refuses a whole-class lesson at the same time as a lesson of one of its streams.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('timetable_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('name', 50);
            $table->time('starts_at');
            $table->time('ends_at');
            $table->unsignedSmallInteger('sort_order');
            $table->boolean('is_break')->default(false);
            $table->timestamps();

            $table->unique(['school_id', 'name']);
            $table->unique(['school_id', 'sort_order']);
            $table->unique(['id', 'school_id']);
        });

        Schema::create('timetable_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('name', 60);
            $table->string('code', 20)->nullable();
            $table->unsignedSmallInteger('capacity')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();

            $table->unique(['school_id', 'name']);
            $table->unique(['id', 'school_id']);
        });

        Schema::create('timetable_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('academic_term_id');
            // ISO day of the week: 1 = Monday ... 7 = Sunday.
            $table->unsignedTinyInteger('weekday');
            $table->unsignedBigInteger('timetable_period_id');
            $table->unsignedBigInteger('school_class_id');
            $table->unsignedBigInteger('class_stream_id')->nullable();
            $table->unsignedBigInteger('subject_id');
            $table->unsignedBigInteger('staff_member_id')->nullable();
            $table->unsignedBigInteger('timetable_room_id')->nullable();
            $table->string('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unsignedBigInteger('stream_key')->virtualAs('IFNULL(class_stream_id, 0)');
            $table->unique(['academic_term_id', 'weekday', 'timetable_period_id', 'school_class_id', 'stream_key'], 'timetable_entries_class_slot_unique');
            // NULL teachers and rooms are not constrained (a lesson may have neither yet).
            $table->unique(['academic_term_id', 'weekday', 'timetable_period_id', 'staff_member_id'], 'timetable_entries_teacher_slot_unique');
            $table->unique(['academic_term_id', 'weekday', 'timetable_period_id', 'timetable_room_id'], 'timetable_entries_room_slot_unique');
            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'academic_term_id']);
            $table->foreign(['academic_term_id', 'school_id'])->references(['id', 'school_id'])->on('academic_terms')->restrictOnDelete();
            $table->foreign(['timetable_period_id', 'school_id'])->references(['id', 'school_id'])->on('timetable_periods')->restrictOnDelete();
            $table->foreign(['school_class_id', 'school_id'])->references(['id', 'school_id'])->on('school_classes')->restrictOnDelete();
            $table->foreign(['class_stream_id', 'school_class_id'], 'timetable_entries_stream_foreign')->references(['id', 'school_class_id'])->on('class_streams')->restrictOnDelete();
            $table->foreign(['subject_id', 'school_id'])->references(['id', 'school_id'])->on('subjects')->restrictOnDelete();
            $table->foreign(['staff_member_id', 'school_id'])->references(['id', 'school_id'])->on('staff_members')->restrictOnDelete();
            $table->foreign(['timetable_room_id', 'school_id'])->references(['id', 'school_id'])->on('timetable_rooms')->restrictOnDelete();
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE timetable_periods ADD CONSTRAINT timetable_periods_times_check CHECK (ends_at > starts_at)');
            DB::statement('ALTER TABLE timetable_entries ADD CONSTRAINT timetable_entries_weekday_check CHECK (weekday BETWEEN 1 AND 7)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('timetable_entries');
        Schema::dropIfExists('timetable_rooms');
        Schema::dropIfExists('timetable_periods');
    }
};

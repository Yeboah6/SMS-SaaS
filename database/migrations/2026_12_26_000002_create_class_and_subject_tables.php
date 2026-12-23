<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 9: the school's own class structure, streams and subjects. Composite foreign keys keep streams, class subjects
 * and teaching assignments inside one school (and streams inside their class).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_classes', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('name', 60);
            $table->string('code', 20);
            // Position in the school's progression (1 = first year). Schools name and number their own classes.
            $table->unsignedSmallInteger('level');
            $table->string('education_level', 30)->nullable();
            $table->string('description', 500)->nullable();
            $table->unsignedSmallInteger('capacity')->nullable();
            $table->string('status', 20)->default('active');
            $table->unsignedBigInteger('class_teacher_id')->nullable();
            $table->timestamps();

            $table->unique(['school_id', 'code']);
            $table->unique(['school_id', 'name']);
            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'status', 'level']);
            $table->foreign(['class_teacher_id', 'school_id'])->references(['id', 'school_id'])->on('staff_members')->restrictOnDelete();
        });

        Schema::create('class_streams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('school_class_id');
            $table->string('name', 40);
            $table->unsignedSmallInteger('capacity')->nullable();
            $table->string('status', 20)->default('active');
            $table->unsignedBigInteger('class_teacher_id')->nullable();
            $table->timestamps();

            $table->unique(['school_class_id', 'name']);
            $table->unique(['id', 'school_id']);
            // Target of enrolment foreign keys: a stream can only be used with its own class.
            $table->unique(['id', 'school_class_id']);
            $table->foreign(['school_class_id', 'school_id'])->references(['id', 'school_id'])->on('school_classes')->restrictOnDelete();
            $table->foreign(['class_teacher_id', 'school_id'])->references(['id', 'school_id'])->on('staff_members')->restrictOnDelete();
        });

        Schema::create('subjects', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->string('code', 20);
            $table->string('description', 500)->nullable();
            $table->string('category', 30);
            $table->string('subject_group', 60)->nullable();
            $table->json('education_levels')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();

            $table->unique(['school_id', 'code']);
            $table->unique(['school_id', 'name']);
            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'status']);
        });

        Schema::create('class_subject', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('school_class_id');
            $table->unsignedBigInteger('subject_id');
            $table->boolean('is_compulsory')->default(true);
            $table->timestamps();

            $table->unique(['school_class_id', 'subject_id']);
            $table->foreign(['school_class_id', 'school_id'])->references(['id', 'school_id'])->on('school_classes')->restrictOnDelete();
            $table->foreign(['subject_id', 'school_id'])->references(['id', 'school_id'])->on('subjects')->restrictOnDelete();
        });

        // Foundation for teacher allocation (Phase 10): which classes, and optionally which subjects, a teacher takes.
        Schema::create('teaching_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('staff_member_id');
            $table->unsignedBigInteger('school_class_id');
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->timestamps();

            // A class-only assignment has no subject; the virtual key lets the unique index cover it.
            $table->unsignedBigInteger('subject_key')->virtualAs('IFNULL(subject_id, 0)');
            $table->unique(['staff_member_id', 'school_class_id', 'subject_key'], 'teaching_assignments_unique');
            $table->foreign(['staff_member_id', 'school_id'])->references(['id', 'school_id'])->on('staff_members')->restrictOnDelete();
            $table->foreign(['school_class_id', 'school_id'])->references(['id', 'school_id'])->on('school_classes')->restrictOnDelete();
            $table->foreign(['subject_id', 'school_id'])->references(['id', 'school_id'])->on('subjects')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teaching_assignments');
        Schema::dropIfExists('class_subject');
        Schema::dropIfExists('subjects');
        Schema::dropIfExists('class_streams');
        Schema::dropIfExists('school_classes');
    }
};

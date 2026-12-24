<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10: examinations and assessment. An examination belongs to a term and uses one of the school's grading
 * systems; its components (continuous assessment, examination ...) carry the weights; papers schedule it per class and
 * subject; marks are entered per paper, component and student. Publishing stores the computed results of that moment,
 * and report cards keep a frozen copy of what was published. Nothing cascades on delete.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('examination_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->string('description')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();

            $table->unique(['school_id', 'name']);
            $table->unique(['id', 'school_id']);
        });

        Schema::create('examinations', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('examination_type_id');
            $table->unsignedBigInteger('academic_year_id');
            $table->unsignedBigInteger('academic_term_id');
            $table->unsignedBigInteger('grading_system_id');
            $table->string('name', 150);
            $table->string('description', 500)->nullable();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('status', 20)->default('draft');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['academic_term_id', 'name']);
            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'academic_year_id', 'status']);
            $table->foreign(['examination_type_id', 'school_id'])->references(['id', 'school_id'])->on('examination_types')->restrictOnDelete();
            $table->foreign(['academic_year_id', 'school_id'])->references(['id', 'school_id'])->on('academic_years')->restrictOnDelete();
            $table->foreign(['academic_term_id', 'school_id'])->references(['id', 'school_id'])->on('academic_terms')->restrictOnDelete();
            $table->foreign(['grading_system_id', 'school_id'])->references(['id', 'school_id'])->on('grading_systems')->restrictOnDelete();
        });

        // The weighted parts of an examination's subject score. Weights add up to 100 before marks can be entered.
        Schema::create('assessment_components', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('examination_id');
            $table->string('name', 60);
            $table->decimal('max_score', 6, 2);
            $table->decimal('weight', 5, 2);
            $table->unsignedSmallInteger('sort_order');
            $table->timestamps();

            $table->unique(['examination_id', 'name']);
            $table->unique(['examination_id', 'sort_order']);
            $table->unique(['id', 'school_id']);
            $table->unique(['id', 'examination_id']);
            $table->foreign(['examination_id', 'school_id'])->references(['id', 'school_id'])->on('examinations')->restrictOnDelete();
        });

        // The schedule of an examination: one paper per class (or stream) and subject, with its marks-entry teacher.
        Schema::create('examination_papers', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('examination_id');
            $table->unsignedBigInteger('school_class_id');
            $table->unsignedBigInteger('class_stream_id')->nullable();
            $table->unsignedBigInteger('subject_id');
            $table->date('paper_date')->nullable();
            $table->time('starts_at')->nullable();
            $table->time('ends_at')->nullable();
            $table->string('venue', 60)->nullable();
            $table->unsignedBigInteger('marks_teacher_id')->nullable();
            $table->string('marks_status', 20)->default('pending');
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unsignedBigInteger('stream_key')->virtualAs('IFNULL(class_stream_id, 0)');
            $table->unique(['examination_id', 'school_class_id', 'stream_key', 'subject_id'], 'examination_papers_unique');
            $table->unique(['id', 'school_id']);
            $table->unique(['id', 'examination_id']);
            $table->index(['school_id', 'paper_date']);
            $table->foreign(['examination_id', 'school_id'])->references(['id', 'school_id'])->on('examinations')->restrictOnDelete();
            $table->foreign(['school_class_id', 'school_id'])->references(['id', 'school_id'])->on('school_classes')->restrictOnDelete();
            $table->foreign(['class_stream_id', 'school_class_id'], 'examination_papers_stream_foreign')->references(['id', 'school_class_id'])->on('class_streams')->restrictOnDelete();
            $table->foreign(['subject_id', 'school_id'])->references(['id', 'school_id'])->on('subjects')->restrictOnDelete();
            $table->foreign(['marks_teacher_id', 'school_id'])->references(['id', 'school_id'])->on('staff_members')->restrictOnDelete();
        });

        // A student's mark for one component of one paper. Absent counts as zero; exempt leaves the component out.
        Schema::create('assessment_marks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('examination_id');
            $table->unsignedBigInteger('examination_paper_id');
            $table->unsignedBigInteger('assessment_component_id');
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('student_enrolment_id');
            $table->decimal('score', 6, 2)->nullable();
            $table->string('status', 20);
            $table->foreignId('entered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['examination_paper_id', 'student_id', 'assessment_component_id'], 'assessment_marks_unique');
            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'student_id']);
            $table->foreign(['examination_id', 'school_id'])->references(['id', 'school_id'])->on('examinations')->restrictOnDelete();
            // The paper and the component must belong to the same examination as the mark.
            $table->foreign(['examination_paper_id', 'examination_id'], 'assessment_marks_paper_foreign')->references(['id', 'examination_id'])->on('examination_papers')->restrictOnDelete();
            $table->foreign(['assessment_component_id', 'examination_id'], 'assessment_marks_component_foreign')->references(['id', 'examination_id'])->on('assessment_components')->restrictOnDelete();
            $table->foreign(['student_id', 'school_id'])->references(['id', 'school_id'])->on('students')->restrictOnDelete();
            $table->foreign(['student_enrolment_id', 'school_id'])->references(['id', 'school_id'])->on('student_enrolments')->restrictOnDelete();
        });

        // Every change to a mark after it was first entered.
        Schema::create('assessment_mark_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('assessment_mark_id');
            $table->decimal('old_score', 6, 2)->nullable();
            $table->string('old_status', 20);
            $table->decimal('new_score', 6, 2)->nullable();
            $table->string('new_status', 20);
            $table->string('reason', 500)->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');

            $table->foreign(['assessment_mark_id', 'school_id'])->references(['id', 'school_id'])->on('assessment_marks')->restrictOnDelete();
        });

        // Each time an examination's results were published (and possibly withdrawn for correction). Kept forever.
        Schema::create('result_publications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('examination_id');
            $table->unsignedSmallInteger('version');
            // True when published with incomplete marks under the school's override policy.
            $table->boolean('incomplete')->default(false);
            $table->string('override_reason', 500)->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at');
            $table->timestamp('withdrawn_at')->nullable();
            $table->foreignId('withdrawn_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('withdrawal_reason', 500)->nullable();
            $table->timestamps();

            // At most one current (not withdrawn) publication per examination.
            $table->unsignedBigInteger('current_examination_id')->nullable()->virtualAs('IF(withdrawn_at IS NULL, examination_id, NULL)');
            $table->unique('current_examination_id');
            $table->unique(['examination_id', 'version']);
            $table->unique(['id', 'school_id']);
            $table->unique(['id', 'examination_id']);
            $table->foreign(['examination_id', 'school_id'])->references(['id', 'school_id'])->on('examinations')->restrictOnDelete();
        });

        // The results as published: computed scores and the grade of the scale at that moment.
        Schema::create('examination_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('result_publication_id');
            $table->unsignedBigInteger('examination_id');
            $table->unsignedBigInteger('examination_paper_id');
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('student_enrolment_id');
            $table->unsignedBigInteger('school_class_id');
            $table->unsignedBigInteger('class_stream_id')->nullable();
            $table->unsignedBigInteger('subject_id');
            // Final weighted percentage; null when incomplete or exempt from every component.
            $table->decimal('score', 5, 2)->nullable();
            $table->json('components');
            $table->boolean('complete');
            $table->boolean('exempt')->default(false);
            $table->string('grade_code', 10)->nullable();
            $table->string('grade_description', 100)->nullable();
            $table->string('grade_remark', 100)->nullable();
            $table->decimal('grade_point', 4, 2)->nullable();
            $table->boolean('is_pass')->nullable();
            $table->unsignedSmallInteger('subject_position')->nullable();
            $table->timestamps();

            $table->unique(['result_publication_id', 'student_id', 'subject_id'], 'examination_results_unique');
            $table->index(['school_id', 'student_id']);
            $table->index(['examination_id', 'school_class_id', 'subject_id'], 'examination_results_class_subject_index');
            $table->foreign(['result_publication_id', 'examination_id'], 'examination_results_publication_foreign')->references(['id', 'examination_id'])->on('result_publications')->restrictOnDelete();
            $table->foreign(['examination_id', 'school_id'])->references(['id', 'school_id'])->on('examinations')->restrictOnDelete();
            $table->foreign(['examination_paper_id', 'school_id'])->references(['id', 'school_id'])->on('examination_papers')->restrictOnDelete();
            $table->foreign(['student_id', 'school_id'])->references(['id', 'school_id'])->on('students')->restrictOnDelete();
            $table->foreign(['student_enrolment_id', 'school_id'])->references(['id', 'school_id'])->on('student_enrolments')->restrictOnDelete();
            $table->foreign(['school_class_id', 'school_id'])->references(['id', 'school_id'])->on('school_classes')->restrictOnDelete();
            $table->foreign(['subject_id', 'school_id'])->references(['id', 'school_id'])->on('subjects')->restrictOnDelete();
        });

        // A student's report card for an examination. Drafts collect remarks; publishing freezes a snapshot of the content.
        Schema::create('report_cards', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('examination_id');
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('student_enrolment_id');
            $table->unsignedBigInteger('school_class_id');
            $table->unsignedBigInteger('class_stream_id')->nullable();
            $table->unsignedBigInteger('academic_term_id');
            $table->unsignedSmallInteger('version')->default(1);
            $table->string('status', 20)->default('draft');
            $table->text('class_teacher_remark')->nullable();
            $table->foreignId('class_teacher_remark_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('head_remark')->nullable();
            $table->foreignId('head_remark_by')->nullable()->constrained('users')->nullOnDelete();
            // Subject teachers' remarks, keyed by subject id.
            $table->json('subject_remarks')->nullable();
            $table->unsignedBigInteger('result_publication_id')->nullable();
            $table->json('snapshot')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('withdrawn_at')->nullable();
            $table->string('withdrawal_reason', 500)->nullable();
            $table->timestamps();

            // At most one draft or published card per student and examination; withdrawn versions stay as history.
            $table->unsignedBigInteger('live_student_id')->nullable()->virtualAs("IF(status IN ('draft', 'published'), student_id, NULL)");
            $table->unique(['examination_id', 'live_student_id'], 'report_cards_live_unique');
            $table->unique(['examination_id', 'student_id', 'version'], 'report_cards_version_unique');
            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'academic_term_id', 'school_class_id'], 'report_cards_term_class_index');
            $table->foreign(['examination_id', 'school_id'])->references(['id', 'school_id'])->on('examinations')->restrictOnDelete();
            $table->foreign(['student_id', 'school_id'])->references(['id', 'school_id'])->on('students')->restrictOnDelete();
            $table->foreign(['student_enrolment_id', 'school_id'])->references(['id', 'school_id'])->on('student_enrolments')->restrictOnDelete();
            $table->foreign(['school_class_id', 'school_id'])->references(['id', 'school_id'])->on('school_classes')->restrictOnDelete();
            $table->foreign(['academic_term_id', 'school_id'])->references(['id', 'school_id'])->on('academic_terms')->restrictOnDelete();
            $table->foreign(['result_publication_id', 'examination_id'], 'report_cards_publication_foreign')->references(['id', 'examination_id'])->on('result_publications')->restrictOnDelete();
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE examinations ADD CONSTRAINT examinations_dates_check CHECK (ends_on >= starts_on)');
            DB::statement('ALTER TABLE assessment_components ADD CONSTRAINT assessment_components_values_check CHECK (max_score > 0 AND weight > 0 AND weight <= 100)');
            DB::statement('ALTER TABLE examination_papers ADD CONSTRAINT examination_papers_times_check CHECK (starts_at IS NULL OR ends_at IS NULL OR ends_at > starts_at)');
            DB::statement("ALTER TABLE assessment_marks ADD CONSTRAINT assessment_marks_score_check CHECK ((status = 'scored' AND score IS NOT NULL AND score >= 0) OR (status <> 'scored' AND score IS NULL))");
            DB::statement('ALTER TABLE examination_results ADD CONSTRAINT examination_results_score_check CHECK (score IS NULL OR (score >= 0 AND score <= 100))');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('report_cards');
        Schema::dropIfExists('examination_results');
        Schema::dropIfExists('result_publications');
        Schema::dropIfExists('assessment_mark_revisions');
        Schema::dropIfExists('assessment_marks');
        Schema::dropIfExists('examination_papers');
        Schema::dropIfExists('assessment_components');
        Schema::dropIfExists('examinations');
        Schema::dropIfExists('examination_types');
    }
};

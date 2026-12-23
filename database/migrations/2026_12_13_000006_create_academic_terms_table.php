<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academic_terms', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('school_id');
            $table->unsignedBigInteger('academic_year_id');
            $table->string('name', 50);
            $table->unsignedTinyInteger('term_number');
            $table->date('start_date');
            $table->date('end_date');
            $table->string('status', 20)->default('planned');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            // Holds school_id only while the term is active: at most one active term per school.
            $table->unsignedBigInteger('active_school_id')->virtualAs("IF(status = 'active', school_id, NULL)")->nullable();

            $table->foreign('school_id')->references('id')->on('schools')->restrictOnDelete();
            // A term must belong to a year of the same school.
            $table->foreign(['academic_year_id', 'school_id'])->references(['id', 'school_id'])->on('academic_years')->restrictOnDelete();

            $table->unique(['academic_year_id', 'term_number']);
            $table->unique(['academic_year_id', 'name']);
            $table->unique('active_school_id');
            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'start_date', 'end_date']);
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE academic_terms ADD CONSTRAINT academic_terms_dates_check CHECK (end_date > start_date)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('academic_terms');
    }
};

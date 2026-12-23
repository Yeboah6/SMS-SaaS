<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academic_years', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('name', 50);
            $table->date('start_date');
            $table->date('end_date');
            $table->string('status', 20)->default('planned');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            // Holds school_id only while the year is active: at most one active year per school.
            $table->unsignedBigInteger('active_school_id')->virtualAs("IF(status = 'active', school_id, NULL)")->nullable();

            $table->unique(['school_id', 'name']);
            $table->unique('active_school_id');
            // Target of composite foreign keys that keep child rows inside the same school.
            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'start_date', 'end_date']);
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE academic_years ADD CONSTRAINT academic_years_dates_check CHECK (end_date > start_date)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('academic_years');
    }
};

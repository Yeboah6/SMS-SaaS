<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 8: school profile details collected during onboarding, codes for academic years and terms, and an optional
 * telephone number on the global account (asked of a new school administrator).
 * Every new column is nullable, so rows created before this phase stay valid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone', 32)->nullable()->after('email');
        });

        Schema::table('school_profiles', function (Blueprint $table) {
            $table->string('category', 30)->nullable()->after('legal_name');
            $table->json('education_levels')->nullable()->after('category');
            $table->string('postal_address')->nullable()->after('district');
            $table->char('primary_color', 7)->nullable()->after('logo_path');
            $table->char('secondary_color', 7)->nullable()->after('primary_color');
        });

        Schema::table('academic_years', function (Blueprint $table) {
            $table->string('code', 20)->nullable()->after('name');
            $table->unique(['school_id', 'code']);
        });

        Schema::table('academic_terms', function (Blueprint $table) {
            $table->string('code', 20)->nullable()->after('name');
            $table->unique(['academic_year_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::table('academic_terms', function (Blueprint $table) {
            $table->dropUnique(['academic_year_id', 'code']);
            $table->dropColumn('code');
        });

        Schema::table('academic_years', function (Blueprint $table) {
            $table->dropUnique(['school_id', 'code']);
            $table->dropColumn('code');
        });

        Schema::table('school_profiles', function (Blueprint $table) {
            $table->dropColumn(['category', 'education_levels', 'postal_address', 'primary_color', 'secondary_color']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('phone');
        });
    }
};

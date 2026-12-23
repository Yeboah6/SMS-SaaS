<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 8: public school registrations awaiting email confirmation, onboarding progress per school, and school-owned
 * grading systems. Nothing here deletes school data in cascade.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A public registration before its email address is confirmed. No school or account exists yet.
        Schema::create('school_registrations', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('email');
            $table->char('token_hash', 64)->unique();
            $table->string('school_name');
            $table->string('subdomain', 63);
            // Encrypted: school details, administrator details and the plan choice. Never the password itself.
            $table->text('payload');
            $table->string('password_hash')->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestamp('expires_at');
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('school_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();

            $table->index(['email', 'status']);
            $table->index(['status', 'expires_at']);
        });

        Schema::create('school_onboardings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->unique()->constrained()->restrictOnDelete();
            $table->string('status', 20)->default('not_started');
            $table->string('source', 20);
            $table->foreignId('registered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('administrator_email')->nullable();
            $table->foreignId('selected_plan_id')->nullable()->constrained('subscription_plans')->nullOnDelete();
            $table->string('selected_plan_option', 20)->nullable();
            $table->string('selected_billing_frequency', 20)->nullable();
            $table->json('steps')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamp('reminder_sent_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('abandoned_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'last_activity_at']);
            $table->index('registered_by');
        });

        Schema::create('grading_systems', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->string('description', 500)->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            // Holds school_id only for the default system: at most one default per school.
            $table->unsignedBigInteger('default_school_id')->virtualAs('IF(is_default, school_id, NULL)')->nullable();

            $table->unique(['school_id', 'name']);
            $table->unique('default_school_id');
            $table->unique(['id', 'school_id']);
        });

        Schema::create('grading_bands', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('school_id');
            $table->unsignedBigInteger('grading_system_id');
            $table->string('code', 10);
            $table->string('description', 100)->nullable();
            $table->decimal('min_score', 5, 2);
            $table->decimal('max_score', 5, 2);
            $table->string('remark', 100)->nullable();
            $table->unsignedSmallInteger('sort_order');
            $table->boolean('is_pass');
            $table->timestamps();

            $table->foreign('school_id')->references('id')->on('schools')->restrictOnDelete();
            // A band must belong to a grading system of the same school.
            $table->foreign(['grading_system_id', 'school_id'])->references(['id', 'school_id'])->on('grading_systems')->restrictOnDelete();

            $table->unique(['grading_system_id', 'code']);
            $table->unique(['grading_system_id', 'sort_order']);
            $table->index('school_id');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE grading_bands ADD CONSTRAINT grading_bands_range_check CHECK (min_score >= 0 AND max_score <= 100 AND min_score <= max_score)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('grading_bands');
        Schema::dropIfExists('grading_systems');
        Schema::dropIfExists('school_onboardings');
        Schema::dropIfExists('school_registrations');
    }
};

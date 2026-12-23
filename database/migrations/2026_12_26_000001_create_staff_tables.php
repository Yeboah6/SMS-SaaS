<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 9: per-school counters, and staff. Teachers and other staff share one staff record (category says which), so a
 * person never has two contradicting staff identities in one school. Nothing here cascades on delete.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Collision-safe counters (admission numbers, staff numbers): the row is locked while a number is taken.
        Schema::create('school_sequences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('name', 50);
            $table->unsignedBigInteger('next_value')->default(1);
            $table->timestamps();

            $table->unique(['school_id', 'name']);
        });

        Schema::create('staff_members', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            // The person's global account, when they have one. Employment status never changes the account itself.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('invitation_id')->nullable()->constrained('school_invitations')->nullOnDelete();
            $table->string('staff_number', 30);
            $table->string('category', 20);
            $table->string('first_name', 60);
            $table->string('middle_name', 60)->nullable();
            $table->string('last_name', 60);
            $table->string('gender', 20)->nullable();
            $table->date('date_of_birth')->nullable();
            $table->string('photo_path')->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('email')->nullable();
            $table->string('address_line')->nullable();
            $table->string('city', 100)->nullable();
            $table->string('region', 100)->nullable();
            $table->date('employment_date')->nullable();
            $table->string('employment_type', 30);
            $table->string('employment_status', 30)->default('active');
            $table->timestamp('status_changed_at')->nullable();
            $table->string('job_title', 100)->nullable();
            $table->string('department', 100)->nullable();
            $table->text('qualifications')->nullable();
            $table->text('certifications')->nullable();
            $table->text('previous_experience')->nullable();
            $table->json('specializations')->nullable();
            $table->string('emergency_contact_name', 120)->nullable();
            $table->string('emergency_contact_phone', 32)->nullable();
            $table->string('emergency_contact_relationship', 60)->nullable();
            $table->text('notes')->nullable();
            // Current internal identity (also kept, with retired ones, in staff_identities).
            $table->string('internal_identity', 191)->nullable()->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['school_id', 'staff_number']);
            $table->unique(['school_id', 'user_id']);
            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'category', 'employment_status']);
            $table->index(['school_id', 'last_name', 'first_name']);
        });

        // Every internal identity ever assigned. The global unique index means an identity is never given to two people,
        // not even after it was retired.
        Schema::create('staff_identities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('staff_member_id');
            $table->string('identity', 191)->unique();
            $table->string('status', 20);
            $table->timestamp('assigned_at');
            $table->timestamp('retired_at')->nullable();
            $table->string('reason')->nullable();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->foreign(['staff_member_id', 'school_id'])->references(['id', 'school_id'])->on('staff_members')->restrictOnDelete();
            $table->index(['staff_member_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_identities');
        Schema::dropIfExists('staff_members');
        Schema::dropIfExists('school_sequences');
    }
};

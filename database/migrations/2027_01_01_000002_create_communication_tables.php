<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 12 (communication): school announcements with their audience and resolved recipients, each member's
 * notification preferences, a delivery log per message and channel, and the school's own wording of its message
 * templates. Every table is school-owned (school_id, composite keys to other school records). SMS appears only as a
 * channel name: nothing here sends SMS or touches the SMS wallet (Phase 13).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('title', 160);
            $table->text('body');
            $table->string('category', 20)->default('general');
            $table->boolean('is_important')->default(false);
            // Who receives it: everyone, or any of staff, teachers, parents and students (see announcement_targets
            // for a narrowing to classes or streams).
            $table->json('audiences');
            $table->boolean('send_email')->default(false);
            $table->string('status', 20)->default('draft');
            $table->timestamp('publish_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('recipient_count')->default(0);
            $table->timestamp('archived_at')->nullable();
            $table->foreignId('archived_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'status', 'publish_at']);
            $table->index(['school_id', 'published_at']);
        });

        Schema::create('announcement_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('announcement_id');
            $table->unsignedBigInteger('school_class_id');
            $table->unsignedBigInteger('class_stream_id')->nullable();
            $table->timestamps();

            $table->index(['announcement_id']);
            $table->foreign(['announcement_id', 'school_id'])->references(['id', 'school_id'])->on('announcements')->cascadeOnDelete();
            $table->foreign(['school_class_id', 'school_id'])->references(['id', 'school_id'])->on('school_classes')->restrictOnDelete();
            $table->foreign(['class_stream_id', 'school_id'])->references(['id', 'school_id'])->on('class_streams')->restrictOnDelete();
        });

        Schema::create('announcement_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('announcement_id');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Why this person receives it: staff, teacher, parent or student.
            $table->string('audience', 20);
            $table->timestamp('read_at')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['announcement_id', 'user_id']);
            $table->index(['school_id', 'user_id', 'read_at']);
            $table->foreign(['announcement_id', 'school_id'])->references(['id', 'school_id'])->on('announcements')->cascadeOnDelete();
        });

        Schema::create('notification_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('category', 30);
            $table->string('channel', 20);
            $table->boolean('enabled');
            $table->timestamps();

            $table->unique(['school_id', 'user_id', 'category', 'channel'], 'notification_preferences_unique');
        });

        Schema::create('notification_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->uuid('notification_id')->nullable();
            $table->string('channel', 20);
            $table->string('category', 30);
            $table->string('event', 60);
            $table->string('subject', 200);
            // queued, sent, failed or skipped (with the reason)
            $table->string('status', 20);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('error', 500)->nullable();
            // Stops the same message reaching the same person twice through the same channel.
            $table->string('dedupe_key', 150)->nullable();
            $table->nullableMorphs('source');
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();

            $table->unique(['school_id', 'dedupe_key', 'user_id', 'channel'], 'notification_deliveries_dedupe_unique');
            $table->index(['school_id', 'status', 'created_at']);
            $table->index(['notification_id']);
        });

        Schema::create('communication_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('key', 40);
            $table->string('subject', 200);
            $table->text('body');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['school_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('communication_templates');
        Schema::dropIfExists('notification_deliveries');
        Schema::dropIfExists('notification_preferences');
        Schema::dropIfExists('announcement_recipients');
        Schema::dropIfExists('announcement_targets');
        Schema::dropIfExists('announcements');
    }
};

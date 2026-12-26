<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 13: school storage usage. One row per physical file a school owns, written when the file is stored and
 * closed (deleted_at) when the file itself is removed from the disk. A school's usage is the sum of its open rows.
 * The owner tables (documents, attachments, photos, logos) keep their own descriptive fields; this table holds only
 * what the quota needs. Additive only; existing files are registered by `php artisan storage:scan`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stored_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('disk', 40);
            $table->string('path', 500);
            // sha256 of the path: the same file on the same disk is recorded once.
            $table->char('path_hash', 64);
            $table->string('category', 30);
            $table->unsignedBigInteger('size_bytes');
            $table->nullableMorphs('owner');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('deleted_at')->nullable();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['disk', 'path_hash']);
            $table->index(['school_id', 'deleted_at']);
            $table->index(['school_id', 'category', 'deleted_at']);
            $table->index(['school_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stored_files');
    }
};

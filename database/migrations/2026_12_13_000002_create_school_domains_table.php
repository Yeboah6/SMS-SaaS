<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_domains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('domain', 253)->unique();
            $table->string('type', 20)->default('subdomain');
            $table->boolean('is_primary')->default(false);
            $table->string('verification_status', 20)->default('pending');
            $table->string('verification_token', 64)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();

            // Holds school_id only for the primary domain, so MySQL can enforce one primary domain per school.
            $table->unsignedBigInteger('primary_school_id')->virtualAs('IF(is_primary, school_id, NULL)')->nullable();
            $table->unique('primary_school_id');

            $table->index(['school_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('school_domains');
    }
};

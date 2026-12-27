<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 14 (audit). Additive only: existing audit entries are kept as they are (no user agent was recorded for them).
 * - user_agent: the browser or client of the request that caused the entry (truncated to 255 characters), next to the
 *   IP address the logs already keep. Empty for entries written by scheduled jobs and the console.
 * - school_audit_logs (school_id, user_id, created_at): the school activity log filtered by who did something.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('school_audit_logs', function (Blueprint $table) {
            $table->string('user_agent', 255)->nullable()->after('ip_address');
            $table->index(['school_id', 'user_id', 'created_at']);
        });

        Schema::table('platform_audit_logs', function (Blueprint $table) {
            $table->string('user_agent', 255)->nullable()->after('ip_address');
        });
    }

    public function down(): void
    {
        Schema::table('school_audit_logs', function (Blueprint $table) {
            $table->dropIndex(['school_id', 'user_id', 'created_at']);
            $table->dropColumn('user_agent');
        });

        Schema::table('platform_audit_logs', function (Blueprint $table) {
            $table->dropColumn('user_agent');
        });
    }
};

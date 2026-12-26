<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 12 (portals). Additive only.
 *
 * - school_invitations learns what an invitation is for: an ordinary membership (as before), or a parent or student
 *   portal account for one guardian or student record. Accepting such an invitation links the record to the account;
 *   nothing is ever linked because an email address or phone number matches.
 * - notifications gets the school a notification belongs to, so each school's notification centre reads only its own
 *   rows for an account that belongs to several schools. Existing school subscription alerts carry the school in
 *   their data and are filled in; platform notifications stay without a school.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('school_invitations', function (Blueprint $table) {
            $table->string('purpose', 20)->default('membership')->after('intended_role_id');
            $table->unsignedBigInteger('guardian_id')->nullable()->after('purpose');
            $table->unsignedBigInteger('student_id')->nullable()->after('guardian_id');

            $table->foreign(['guardian_id', 'school_id'])->references(['id', 'school_id'])->on('guardians')->restrictOnDelete();
            $table->foreign(['student_id', 'school_id'])->references(['id', 'school_id'])->on('students')->restrictOnDelete();
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->foreignId('school_id')->nullable()->after('notifiable_id')->constrained()->nullOnDelete();
            $table->index(['notifiable_type', 'notifiable_id', 'school_id', 'read_at'], 'notifications_recipient_school_index');
        });

        // School subscription alerts (Phase 6/7) were stored with the school in their data only.
        DB::table('notifications')->where('type', 'App\\Notifications\\Subscriptions\\SchoolSubscriptionAlert')->whereNull('school_id')
            ->orderBy('created_at')->get(['id', 'data'])
            ->each(function (object $row): void {
                $schoolId = json_decode((string) $row->data, true)['school_id'] ?? null;

                if (is_int($schoolId) || ctype_digit((string) $schoolId)) {
                    DB::table('notifications')->where('id', $row->id)->update(['school_id' => (int) $schoolId]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropIndex('notifications_recipient_school_index');
            $table->dropConstrainedForeignId('school_id');
        });

        Schema::table('school_invitations', function (Blueprint $table) {
            $table->dropForeign(['guardian_id', 'school_id']);
            $table->dropForeign(['student_id', 'school_id']);
            // MySQL created these indexes for the foreign keys; they outlive the constraints.
            $table->dropIndex('school_invitations_guardian_id_school_id_foreign');
            $table->dropIndex('school_invitations_student_id_school_id_foreign');
            $table->dropColumn(['purpose', 'guardian_id', 'student_id']);
        });
    }
};

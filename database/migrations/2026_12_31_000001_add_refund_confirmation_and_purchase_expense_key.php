<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 11.1, additive.
 *
 * fee_refunds: a refund made through the payment provider is recorded as awaiting the provider and only completed when
 * someone confirms it with the provider's refund reference; until then it changes no balance and refunded_on (the
 * date the money went back) is empty. Rows recorded before this migration were paid back by the school with one of
 * its own methods (the online method could not be chosen for a refund) and their effects are already applied, so they
 * become channel "school", status "completed", unchanged otherwise.
 *
 * inventory_purchases: one expense records at most one received purchase, so the same spending cannot be linked
 * twice. Every purchase already links its own expense or none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fee_refunds', function (Blueprint $table) {
            $table->string('channel', 20)->default('school')->after('school_payment_method_id');
            $table->string('status', 20)->default('completed')->after('channel');
            $table->string('external_reference', 100)->nullable()->after('transaction_reference');
            $table->foreignId('confirmed_by')->nullable()->after('recorded_by')->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable()->after('confirmed_by');
            $table->string('confirmation_note', 500)->nullable()->after('confirmed_at');
            $table->foreignId('cancelled_by')->nullable()->after('confirmation_note')->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable()->after('cancelled_by');
            $table->string('cancellation_reason', 500)->nullable()->after('cancelled_at');

            // A provider's refund reference is recorded once per school: confirming the same provider refund twice
            // (on two refund records) is refused by the database as well as by the service.
            $table->unique(['school_id', 'external_reference']);
            $table->index(['school_id', 'status']);
        });

        Schema::table('fee_refunds', function (Blueprint $table) {
            $table->date('refunded_on')->nullable()->change();
        });

        Schema::table('inventory_purchases', function (Blueprint $table) {
            $table->unique('expense_id');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_purchases', function (Blueprint $table) {
            $table->dropUnique(['expense_id']);
        });

        // A refund still awaiting the provider has no refund date; give it its recording date so the column can be
        // required again (the rows themselves are kept).
        DB::table('fee_refunds')->whereNull('refunded_on')->update(['refunded_on' => DB::raw('DATE(created_at)')]);

        Schema::table('fee_refunds', function (Blueprint $table) {
            $table->date('refunded_on')->nullable(false)->change();
        });

        Schema::table('fee_refunds', function (Blueprint $table) {
            $table->dropForeign(['confirmed_by']);
            $table->dropForeign(['cancelled_by']);
            $table->dropUnique(['school_id', 'external_reference']);
            $table->dropIndex(['school_id', 'status']);
            $table->dropColumn(['channel', 'status', 'external_reference', 'confirmed_by', 'confirmed_at', 'confirmation_note', 'cancelled_by', 'cancelled_at', 'cancellation_reason']);
        });
    }
};

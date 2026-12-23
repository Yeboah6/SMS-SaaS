<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * School-owned subscription records. Every table carries school_id; child tables reference the subscription through a
 * composite (id, school_id) foreign key so a row can never point at another school's subscription. Nothing cascades:
 * subscription history is never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        // One subscription record per school. Its lifecycle (trial, renewals, expiry, reactivation) happens on this row;
        // the history lives in subscription_periods, subscription_changes, subscription_billing_actions and subscription_events.
        Schema::create('school_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('reference', 20)->unique();
            $table->foreignId('school_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('subscription_plan_id')->constrained()->restrictOnDelete();
            $table->string('status', 20);
            $table->string('billing_frequency', 20)->nullable();
            $table->char('currency', 3);
            // Snapshot of the price of the current period (NULL during a trial).
            $table->decimal('price_amount', 12, 2)->nullable();
            $table->foreignId('price_id')->nullable()->constrained('prices')->restrictOnDelete();
            $table->json('plan_snapshot');
            // Enterprise arrangements, set by the platform only.
            $table->decimal('price_override', 12, 2)->nullable();
            $table->unsignedInteger('student_capacity_override')->nullable();
            $table->unsignedInteger('sms_allowance_override')->nullable();
            $table->unsignedInteger('storage_quota_override_mb')->nullable();
            // Trial (a school gets one trial, ever: trial_started_at is never cleared).
            $table->timestamp('trial_started_at')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            // Paid period
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->timestamp('activated_at')->nullable();
            // Failed payment and grace
            $table->timestamp('past_due_at')->nullable();
            $table->timestamp('grace_ends_at')->nullable();
            // Cancellation
            $table->boolean('cancel_at_period_end')->default(false);
            $table->timestamp('cancellation_requested_at')->nullable();
            $table->string('cancellation_reason', 500)->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('expired_at')->nullable();
            // Suspension
            $table->timestamp('suspended_at')->nullable();
            $table->string('suspension_reason', 500)->nullable();
            $table->string('status_before_suspension', 20)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['id', 'school_id']);
            $table->index(['status', 'trial_ends_at']);
            $table->index(['status', 'current_period_end']);
            $table->index(['status', 'grace_ends_at']);
            $table->index('subscription_plan_id');
        });

        // Amounts due, handed to the payment layer (Phase 7). Not invoices and not payments.
        Schema::create('subscription_billing_actions', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('reference', 24)->unique();
            $table->unsignedBigInteger('school_id');
            $table->unsignedBigInteger('school_subscription_id');
            $table->string('type', 30);
            $table->string('status', 20)->default('pending');
            $table->char('currency', 3);
            $table->decimal('amount', 12, 2);
            $table->string('description');
            $table->json('payload');
            $table->timestamp('due_at')->nullable();
            // A quote that stops being payable (for example an upgrade quoted for a period that has ended).
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancellation_reason')->nullable();
            $table->unsignedSmallInteger('failure_count')->default(0);
            $table->timestamp('last_failed_at')->nullable();
            $table->string('last_failure_reason')->nullable();
            // Filled from verified payment confirmations only. No card, wallet or account details are ever stored.
            $table->string('payment_provider', 30)->nullable();
            $table->string('payment_reference', 100)->nullable()->unique();
            // Protects scheduled processing from creating the same renewal twice.
            $table->string('idempotency_key', 150)->nullable()->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->foreign('school_id', 'sba_school_fk')->references('id')->on('schools')->restrictOnDelete();
            $table->foreign(['school_subscription_id', 'school_id'], 'sba_subscription_fk')->references(['id', 'school_id'])->on('school_subscriptions')->restrictOnDelete();
            $table->index(['school_id', 'status']);
            $table->index(['status', 'type']);
            $table->index(['status', 'expires_at']);
        });

        Schema::create('subscription_periods', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('school_id');
            $table->unsignedBigInteger('school_subscription_id');
            $table->foreignId('subscription_plan_id')->constrained()->restrictOnDelete();
            $table->string('kind', 10); // trial | paid
            $table->string('billing_frequency', 20)->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->char('currency', 3);
            $table->decimal('amount', 12, 2)->nullable();
            $table->json('plan_snapshot');
            $table->foreignId('billing_action_id')->nullable()->constrained('subscription_billing_actions', 'id', null)->restrictOnDelete();
            $table->timestamps();

            $table->foreign('school_id', 'sper_school_fk')->references('id')->on('schools')->restrictOnDelete();
            $table->foreign(['school_subscription_id', 'school_id'], 'sper_subscription_fk')->references(['id', 'school_id'])->on('school_subscriptions')->restrictOnDelete();
            $table->unique(['school_subscription_id', 'starts_at']);
            $table->index(['school_id', 'starts_at']);
        });

        Schema::create('subscription_changes', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('school_id');
            $table->unsignedBigInteger('school_subscription_id');
            $table->string('type', 20);
            $table->string('status', 20);
            $table->foreignId('from_plan_id')->constrained('subscription_plans')->restrictOnDelete();
            $table->foreignId('to_plan_id')->constrained('subscription_plans')->restrictOnDelete();
            $table->string('billing_frequency', 20)->nullable();
            $table->timestamp('effective_at')->nullable();
            $table->char('currency', 3);
            $table->decimal('prorated_amount', 12, 2)->nullable();
            $table->json('proration')->nullable();
            $table->foreignId('billing_action_id')->nullable()->constrained('subscription_billing_actions', 'id', null)->restrictOnDelete();
            $table->string('blocked_reason')->nullable();
            $table->timestamp('last_blocked_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // At most one open (pending or scheduled) change per subscription.
            $table->unsignedBigInteger('open_subscription_id')->virtualAs("IF(status IN ('pending_payment', 'scheduled'), school_subscription_id, NULL)")->nullable();
            $table->unique('open_subscription_id');

            $table->foreign('school_id', 'schg_school_fk')->references('id')->on('schools')->restrictOnDelete();
            $table->foreign(['school_subscription_id', 'school_id'], 'schg_subscription_fk')->references(['id', 'school_id'])->on('school_subscriptions')->restrictOnDelete();
            $table->index(['status', 'effective_at']);
            $table->index(['school_id', 'created_at']);
        });

        // Add-ons bought by a school.
        Schema::create('subscription_addons', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('school_id');
            $table->unsignedBigInteger('school_subscription_id');
            $table->foreignId('addon_id')->constrained()->restrictOnDelete();
            $table->string('type', 30);
            $table->unsignedInteger('quantity');
            // quantity x unit_quantity (students, SMS credits, MB). NULL for services.
            $table->unsignedInteger('units')->nullable();
            $table->char('currency', 3);
            $table->decimal('unit_price', 12, 2);
            $table->decimal('amount', 12, 2);
            $table->string('billing_frequency', 20)->nullable();
            $table->json('addon_snapshot');
            $table->string('status', 20);
            $table->string('fulfilment_status', 20)->default('not_applicable');
            $table->string('fulfilment_notes', 500)->nullable();
            $table->foreignId('billing_action_id')->nullable()->constrained('subscription_billing_actions', 'id', null)->restrictOnDelete();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->foreign('school_id', 'sadd_school_fk')->references('id')->on('schools')->restrictOnDelete();
            $table->foreign(['school_subscription_id', 'school_id'], 'sadd_subscription_fk')->references(['id', 'school_id'])->on('school_subscriptions')->restrictOnDelete();
            $table->index(['school_id', 'type', 'status']);
            $table->index(['status', 'fulfilment_status']);
        });

        // Append-only history. Also the idempotency record for payment outcomes and scheduled notices.
        Schema::create('subscription_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('school_id');
            $table->unsignedBigInteger('school_subscription_id');
            $table->string('type', 40);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->foreignId('from_plan_id')->nullable()->constrained('subscription_plans')->restrictOnDelete();
            $table->foreignId('to_plan_id')->nullable()->constrained('subscription_plans')->restrictOnDelete();
            $table->json('data')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('idempotency_key', 150)->nullable()->unique();
            $table->dateTime('occurred_at');
            $table->timestamp('created_at')->nullable();

            $table->foreign('school_id', 'sevt_school_fk')->references('id')->on('schools')->restrictOnDelete();
            $table->foreign(['school_subscription_id', 'school_id'], 'sevt_subscription_fk')->references(['id', 'school_id'])->on('school_subscriptions')->restrictOnDelete();
            $table->index(['school_id', 'occurred_at']);
            $table->index(['type', 'occurred_at']);
            $table->index(['school_subscription_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_events');
        Schema::dropIfExists('subscription_addons');
        Schema::dropIfExists('subscription_changes');
        Schema::dropIfExists('subscription_periods');
        Schema::dropIfExists('subscription_billing_actions');
        Schema::dropIfExists('school_subscriptions');
    }
};

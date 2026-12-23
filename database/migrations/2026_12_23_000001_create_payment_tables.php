<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7: payments, invoices, receipts, refunds and provider webhook events.
 *
 * Financial history is never cascaded away: every foreign key restricts deletion. No card number, CVV, PIN, mobile money
 * credential, API key or webhook secret is stored anywhere in these tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        // An amount owed: one per Phase 6 billing action (payment request).
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('number', 30)->unique();
            $table->unsignedBigInteger('school_id');
            $table->unsignedBigInteger('school_subscription_id')->nullable();
            $table->unsignedBigInteger('subscription_billing_action_id')->unique();
            $table->string('purpose', 30);
            $table->string('description');
            $table->char('currency', 3);
            $table->decimal('amount', 12, 2);
            $table->decimal('amount_paid', 12, 2)->default(0);
            // issued | paid | overdue | cancelled
            $table->string('status', 20)->default('issued');
            $table->timestamp('issued_at');
            $table->timestamp('due_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('overdue_notified_at')->nullable();
            // School identity, billed item and issuer as they were when the invoice was issued.
            $table->json('snapshot');
            $table->timestamps();

            $table->foreign('school_id', 'inv_school_fk')->references('id')->on('schools')->restrictOnDelete();
            $table->foreign(['school_subscription_id', 'school_id'], 'inv_subscription_fk')->references(['id', 'school_id'])->on('school_subscriptions')->restrictOnDelete();
            $table->foreign('subscription_billing_action_id', 'inv_billing_action_fk')->references('id')->on('subscription_billing_actions')->restrictOnDelete();
            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'status']);
            $table->index(['status', 'due_at']);
        });

        // One payment obligation per invoice; each checkout with a provider is an attempt.
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('reference', 30)->unique();
            $table->unsignedBigInteger('school_id');
            $table->unsignedBigInteger('school_subscription_id')->nullable();
            $table->unsignedBigInteger('subscription_billing_action_id')->unique();
            $table->unsignedBigInteger('invoice_id');
            $table->string('purpose', 30);
            $table->string('description');
            $table->char('currency', 3);
            $table->decimal('amount', 12, 2);
            $table->decimal('refunded_amount', 12, 2)->default(0);
            // pending | processing | successful | failed | cancelled | expired | reversed | partially_refunded | refunded
            $table->string('status', 20)->default('pending');
            $table->string('provider', 20)->nullable();
            $table->string('method', 30)->nullable();
            // Reference of the attempt that succeeded (sent to the provider) and the provider's own transaction id.
            $table->string('provider_reference', 60)->nullable();
            $table->string('provider_transaction_id', 60)->nullable();
            $table->text('checkout_url')->nullable();
            $table->foreignId('initiated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('metadata')->nullable();
            // none | review: the payment needs a person (amount/currency mismatch, paid after the request ended, duplicate).
            $table->string('review_status', 20)->default('none');
            $table->string('review_reason')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('fulfilled_at')->nullable();
            $table->timestamp('last_verified_at')->nullable();
            $table->timestamps();

            $table->foreign('school_id', 'pay_school_fk')->references('id')->on('schools')->restrictOnDelete();
            $table->foreign(['school_subscription_id', 'school_id'], 'pay_subscription_fk')->references(['id', 'school_id'])->on('school_subscriptions')->restrictOnDelete();
            $table->foreign('subscription_billing_action_id', 'pay_billing_action_fk')->references('id')->on('subscription_billing_actions')->restrictOnDelete();
            $table->foreign(['invoice_id', 'school_id'], 'pay_invoice_fk')->references(['id', 'school_id'])->on('invoices')->restrictOnDelete();
            $table->unique(['id', 'school_id']);
            $table->unique(['provider', 'provider_transaction_id'], 'payments_provider_transaction_unique');
            $table->index(['school_id', 'status']);
            $table->index(['status', 'created_at']);
            $table->index('review_status');
            $table->index('provider_reference');
        });

        Schema::create('payment_attempts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('school_id');
            $table->unsignedBigInteger('payment_id');
            $table->unsignedSmallInteger('attempt_number');
            $table->string('provider', 20);
            // Unique reference sent to the provider (Paystack reference / Flutterwave tx_ref).
            $table->string('reference', 40)->unique();
            // initializing | pending | successful | failed | expired | unknown
            $table->string('status', 20)->default('initializing');
            $table->string('method', 30)->nullable();
            $table->text('checkout_url')->nullable();
            $table->string('provider_transaction_id', 60)->nullable();
            $table->string('provider_status', 40)->nullable();
            $table->string('failure_reason')->nullable();
            $table->foreignId('initiated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();

            $table->foreign('school_id', 'patt_school_fk')->references('id')->on('schools')->restrictOnDelete();
            $table->foreign(['payment_id', 'school_id'], 'patt_payment_fk')->references(['id', 'school_id'])->on('payments')->restrictOnDelete();
            $table->unique(['payment_id', 'attempt_number']);
            $table->index(['status', 'started_at']);
        });

        // Issued only for a verified, successful payment.
        Schema::create('receipts', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('number', 30)->unique();
            $table->unsignedBigInteger('school_id');
            $table->unsignedBigInteger('payment_id')->unique();
            $table->unsignedBigInteger('invoice_id');
            $table->char('currency', 3);
            $table->decimal('amount', 12, 2);
            $table->timestamp('issued_at');
            $table->json('snapshot');
            $table->timestamps();

            $table->foreign('school_id', 'rct_school_fk')->references('id')->on('schools')->restrictOnDelete();
            $table->foreign(['payment_id', 'school_id'], 'rct_payment_fk')->references(['id', 'school_id'])->on('payments')->restrictOnDelete();
            $table->foreign(['invoice_id', 'school_id'], 'rct_invoice_fk')->references(['id', 'school_id'])->on('invoices')->restrictOnDelete();
        });

        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('reference', 30)->unique();
            $table->unsignedBigInteger('school_id');
            $table->unsignedBigInteger('payment_id');
            $table->string('provider', 20);
            $table->string('provider_refund_reference', 60)->nullable();
            $table->char('currency', 3);
            $table->decimal('amount', 12, 2);
            // pending | processing | processed | failed | unsupported
            $table->string('status', 20)->default('pending');
            $table->string('reason', 500);
            $table->string('failure_reason')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            // Only one refund per payment may be open at a time (NULL once it is final).
            $table->unsignedBigInteger('open_payment_id')->nullable()->unique();
            $table->timestamps();

            $table->foreign('school_id', 'rfd_school_fk')->references('id')->on('schools')->restrictOnDelete();
            $table->foreign(['payment_id', 'school_id'], 'rfd_payment_fk')->references(['id', 'school_id'])->on('payments')->restrictOnDelete();
            $table->index(['status', 'created_at']);
            $table->index('provider_refund_reference');
        });

        // Platform-owned: webhooks arrive without a school context. Only normalised, non-secret fields are kept.
        Schema::create('payment_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 20);
            // Provider event id when it sends one, otherwise a hash of the signed body: retried deliveries collapse.
            $table->string('dedupe_key', 120);
            $table->string('event_type', 60)->nullable();
            $table->string('reference', 60)->nullable();
            $table->string('provider_transaction_id', 60)->nullable();
            $table->boolean('signature_valid');
            // received | processing | processed | ignored | unmatched | rejected | failed
            $table->string('status', 20);
            $table->json('summary')->nullable();
            $table->string('error')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'dedupe_key']);
            $table->index(['status', 'received_at']);
            $table->index('reference');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_webhook_events');
        Schema::dropIfExists('refunds');
        Schema::dropIfExists('receipts');
        Schema::dropIfExists('payment_attempts');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('invoices');
    }
};

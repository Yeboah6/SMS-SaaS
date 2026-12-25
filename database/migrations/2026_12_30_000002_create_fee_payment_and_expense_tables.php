<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 11: money received from students (payments, their allocation to invoices, refunds, online checkouts) and
 * money the school spends (suppliers, expense categories, expenses). Confirmed payments are never edited or deleted:
 * they are reversed or refunded with a reason. No card number, CVV, PIN, mobile money credential or provider secret
 * is stored anywhere in these tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fee_payments', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('receipt_number', 40);
            $table->unsignedBigInteger('student_id');
            $table->char('currency', 3);
            $table->decimal('amount', 14, 2);
            $table->decimal('refunded_amount', 14, 2)->default(0);
            $table->date('payment_date');
            $table->unsignedBigInteger('school_payment_method_id');
            // The method's type when the payment was taken (the method itself can be renamed or switched off later).
            $table->string('method_type', 20);
            $table->string('transaction_reference', 100)->nullable();
            $table->string('payer_name', 150)->nullable();
            // counter (recorded by staff) | online (verified provider checkout) | sale (inventory sale)
            $table->string('source', 20)->default('counter');
            // confirmed | partially_refunded | refunded | reversed
            $table->string('status', 20)->default('confirmed');
            $table->string('notes', 500)->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reversal_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['school_id', 'receipt_number']);
            // The same mobile money, bank, cheque or provider transaction cannot be recorded twice.
            $table->unique(['school_id', 'school_payment_method_id', 'transaction_reference'], 'fee_payments_method_reference_unique');
            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'payment_date']);
            $table->index(['school_id', 'student_id']);
            $table->index(['school_id', 'status']);
            $table->foreign(['student_id', 'school_id'])->references(['id', 'school_id'])->on('students')->restrictOnDelete();
            $table->foreign(['school_payment_method_id', 'school_id'])->references(['id', 'school_id'])->on('school_payment_methods')->restrictOnDelete();
        });

        // How a payment is spread across a student's invoices. Rows are kept; refunds and reversals are recorded on them.
        Schema::create('fee_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('fee_payment_id');
            $table->unsignedBigInteger('fee_invoice_id');
            $table->decimal('amount', 14, 2);
            $table->decimal('refunded_amount', 14, 2)->default(0);
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();

            $table->unique(['fee_payment_id', 'fee_invoice_id']);
            $table->index(['school_id', 'fee_invoice_id']);
            $table->foreign(['fee_payment_id', 'school_id'])->references(['id', 'school_id'])->on('fee_payments')->restrictOnDelete();
            $table->foreign(['fee_invoice_id', 'school_id'])->references(['id', 'school_id'])->on('fee_invoices')->restrictOnDelete();
        });

        // Money handed back to the payer. It reduces what the payment covers; the invoices it covered become due again.
        Schema::create('fee_refunds', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('reference', 40);
            $table->unsignedBigInteger('fee_payment_id');
            $table->char('currency', 3);
            $table->decimal('amount', 14, 2);
            $table->unsignedBigInteger('school_payment_method_id');
            $table->string('transaction_reference', 100)->nullable();
            $table->string('reason', 500);
            $table->date('refunded_on');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['school_id', 'reference']);
            $table->index(['school_id', 'refunded_on']);
            $table->foreign(['fee_payment_id', 'school_id'])->references(['id', 'school_id'])->on('fee_payments')->restrictOnDelete();
            $table->foreign(['school_payment_method_id', 'school_id'])->references(['id', 'school_id'])->on('school_payment_methods')->restrictOnDelete();
        });

        // An online fee payment with a provider (Paystack or Flutterwave). Recorded as a payment only once the provider
        // confirms it server-side; fee_payment_id is set once, so duplicate webhooks and return visits change nothing.
        Schema::create('fee_checkouts', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            // Sent to the provider (Paystack reference / Flutterwave tx_ref). Never shared with SaaS payment attempts.
            $table->string('reference', 40)->unique();
            $table->unsignedBigInteger('student_id');
            $table->string('provider', 20);
            $table->char('currency', 3);
            $table->decimal('amount', 14, 2);
            // [{invoice_id, amount}] chosen when the checkout started; re-checked against balances when it succeeds.
            $table->json('allocations');
            // initializing | pending | successful | failed | expired | review
            $table->string('status', 20)->default('initializing');
            $table->text('checkout_url')->nullable();
            $table->string('provider_transaction_id', 60)->nullable();
            $table->string('provider_status', 40)->nullable();
            $table->string('failure_reason')->nullable();
            $table->unsignedBigInteger('fee_payment_id')->nullable()->unique();
            $table->foreignId('initiated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_transaction_id']);
            $table->index(['school_id', 'status']);
            $table->foreign(['student_id', 'school_id'])->references(['id', 'school_id'])->on('students')->restrictOnDelete();
            $table->foreign(['fee_payment_id', 'school_id'])->references(['id', 'school_id'])->on('fee_payments')->restrictOnDelete();
        });

        // Vendors the school buys from: payees of expenses and suppliers of inventory purchases.
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('name', 150);
            $table->string('contact_person', 150)->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('email')->nullable();
            $table->string('address')->nullable();
            $table->string('notes', 500)->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();

            $table->unique(['school_id', 'name']);
            $table->unique(['id', 'school_id']);
        });

        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->string('description')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();

            $table->unique(['school_id', 'name']);
            $table->unique(['id', 'school_id']);
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('reference', 40);
            $table->unsignedBigInteger('expense_category_id');
            $table->string('description');
            $table->char('currency', 3);
            $table->decimal('amount', 14, 2);
            $table->date('expense_date');
            $table->unsignedBigInteger('academic_year_id')->nullable();
            $table->unsignedBigInteger('academic_term_id')->nullable();
            $table->unsignedBigInteger('school_payment_method_id')->nullable();
            $table->string('transaction_reference', 100)->nullable();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->string('payee', 150)->nullable();
            // pending | approved | rejected | void
            $table->string('status', 20)->default('pending');
            $table->string('notes', 1000)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['school_id', 'reference']);
            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'expense_date']);
            $table->index(['school_id', 'status']);
            $table->foreign(['expense_category_id', 'school_id'])->references(['id', 'school_id'])->on('expense_categories')->restrictOnDelete();
            $table->foreign(['academic_year_id', 'school_id'])->references(['id', 'school_id'])->on('academic_years')->restrictOnDelete();
            $table->foreign(['academic_term_id', 'school_id'])->references(['id', 'school_id'])->on('academic_terms')->restrictOnDelete();
            $table->foreign(['school_payment_method_id', 'school_id'])->references(['id', 'school_id'])->on('school_payment_methods')->restrictOnDelete();
            $table->foreign(['supplier_id', 'school_id'])->references(['id', 'school_id'])->on('suppliers')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('expense_categories');
        Schema::dropIfExists('suppliers');
        Schema::dropIfExists('fee_checkouts');
        Schema::dropIfExists('fee_refunds');
        Schema::dropIfExists('fee_payment_allocations');
        Schema::dropIfExists('fee_payments');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SMS credit wallet. The ledger (sms_wallet_transactions) is the record of truth; sms_wallets.balance is a cached
 * total that is updated in the same transaction and locked while it changes. No messages are sent in Phase 6.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_wallets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->unique()->constrained()->restrictOnDelete();
            $table->integer('balance')->default(0);
            $table->timestamps();

            $table->unique(['id', 'school_id']);
        });

        Schema::create('sms_wallet_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('school_id');
            $table->unsignedBigInteger('sms_wallet_id');
            $table->string('type', 20);
            // Positive for credits, negative for debits.
            $table->integer('credits');
            $table->integer('balance_after');
            $table->unsignedBigInteger('academic_term_id')->nullable();
            $table->foreignId('subscription_addon_id')->nullable()->constrained(indexName: 'smstx_addon_fk')->restrictOnDelete();
            $table->foreignId('school_subscription_id')->nullable()->constrained(indexName: 'smstx_subscription_fk')->restrictOnDelete();
            // Top-up transaction reference or another idempotency reference.
            $table->string('reference', 100)->nullable()->unique();
            $table->string('description')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            // The included allowance is allocated once per school and academic term.
            $table->unsignedBigInteger('allowance_term_id')->virtualAs("IF(type = 'allowance', academic_term_id, NULL)")->nullable();
            $table->unique(['school_id', 'allowance_term_id'], 'smstx_allowance_term_unique');

            $table->foreign('school_id', 'smstx_school_fk')->references('id')->on('schools')->restrictOnDelete();
            $table->foreign(['sms_wallet_id', 'school_id'], 'smstx_wallet_fk')->references(['id', 'school_id'])->on('sms_wallets')->restrictOnDelete();
            $table->foreign(['academic_term_id', 'school_id'], 'smstx_term_fk')->references(['id', 'school_id'])->on('academic_terms')->restrictOnDelete();
            $table->index(['school_id', 'created_at']);
            $table->index(['school_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_wallet_transactions');
        Schema::dropIfExists('sms_wallets');
    }
};

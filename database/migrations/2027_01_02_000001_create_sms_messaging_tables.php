<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 13: SMS sending on top of the Phase 6 wallet. Additive only.
 *
 * - sms_providers (platform): configured SMS gateways. Credentials and the webhook secret are stored encrypted by the
 *   model (Laravel encrypter); nothing else holds them.
 * - sms_batches (school): one bulk send, confirmed by a member after a preview.
 * - sms_messages (school): one text to one telephone number, with its submission and delivery status, segments and
 *   credits. The text itself is stored encrypted.
 * - sms_delivery_events (platform): every delivery report received from a provider, valid or not, kept as history.
 * - sms_wallets.included_balance / sms_wallet_transactions.included_credits: the part of the balance (and of each
 *   ledger entry) that is the included termly allowance, so included and purchased credits are tracked apart.
 * - addons.max_per_purchase: an optional purchase rule for the catalogue.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_providers', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('name', 100)->unique();
            $table->string('driver', 40);
            $table->boolean('is_active')->default(false);
            $table->boolean('is_default')->default(false);
            $table->text('credentials')->nullable();
            $table->text('webhook_secret')->nullable();
            $table->string('sender_id', 20)->nullable();
            $table->string('endpoint', 255)->nullable();
            $table->unsignedSmallInteger('timeout_seconds')->default(10);
            $table->unsignedTinyInteger('max_attempts')->default(3);
            $table->unsignedSmallInteger('retry_backoff_seconds')->default(60);
            $table->boolean('delivery_reports_enabled')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // At most one default provider.
            $table->unsignedTinyInteger('default_flag')->virtualAs('IF(is_default, 1, NULL)')->nullable();
            $table->unique('default_flag', 'sms_providers_one_default');
        });

        Schema::create('sms_batches', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('category', 30);
            $table->string('title', 150);
            $table->text('body');
            $table->json('audiences');
            $table->json('targets')->nullable();
            // queued, sending, completed, cancelled
            $table->string('status', 20);
            $table->string('encoding', 10);
            $table->unsignedSmallInteger('segments');
            $table->unsignedInteger('recipient_count')->default(0);
            $table->unsignedInteger('estimated_credits')->default(0);
            $table->unsignedInteger('submitted_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'created_at']);
        });

        Schema::create('sms_messages', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('school_id');
            $table->unsignedBigInteger('sms_batch_id')->nullable();
            $table->foreignId('notification_delivery_id')->nullable()->constrained('notification_deliveries')->restrictOnDelete();
            $table->foreignId('sms_provider_id')->nullable()->constrained('sms_providers')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // guardian, staff, student or member, with the id of that school record (or of the account).
            $table->string('recipient_type', 20);
            $table->unsignedBigInteger('recipient_id')->nullable();
            $table->string('recipient_name', 150)->nullable();
            // E.164, e.g. +233241234567.
            $table->string('phone', 20);
            $table->string('category', 30);
            $table->string('event', 60);
            $table->text('body');
            $table->string('encoding', 10);
            $table->unsignedSmallInteger('segments');
            // Credits this message costs (segments x credits per segment).
            $table->unsignedInteger('credits');
            // queued, sending, submitted, failed, skipped
            $table->string('status', 20);
            // null until the provider accepts it; then pending, delivered, undelivered, expired or unknown.
            $table->string('delivery_status', 20)->nullable();
            $table->string('provider_message_id', 120)->nullable();
            $table->string('failure_reason', 255)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedInteger('charged_credits')->default(0);
            $table->unsignedInteger('refunded_credits')->default(0);
            $table->string('dedupe_key', 150)->nullable();
            $table->nullableMorphs('source');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('delivery_checked_at')->nullable();
            $table->timestamps();

            $table->foreign('school_id', 'smsmsg_school_fk')->references('id')->on('schools')->restrictOnDelete();
            $table->foreign(['sms_batch_id', 'school_id'], 'smsmsg_batch_fk')->references(['id', 'school_id'])->on('sms_batches')->restrictOnDelete();
            // The same message never goes to the same number twice.
            $table->unique(['school_id', 'dedupe_key', 'phone'], 'sms_messages_dedupe_unique');
            // A provider's message id identifies one message (delivery reports are matched on it).
            $table->unique(['sms_provider_id', 'provider_message_id'], 'sms_messages_provider_ref_unique');
            $table->index(['school_id', 'created_at']);
            $table->index(['school_id', 'status']);
            $table->index(['sms_batch_id', 'status']);
            $table->index(['status', 'delivery_status', 'submitted_at']);
        });

        Schema::create('sms_delivery_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sms_provider_id')->nullable()->constrained('sms_providers')->restrictOnDelete();
            $table->string('provider', 40);
            // Provider event id, or a hash of the body: a repeated report is recorded once.
            $table->string('dedupe_key', 150)->unique();
            $table->string('provider_message_id', 120)->nullable();
            $table->foreignId('sms_message_id')->nullable()->constrained('sms_messages')->restrictOnDelete();
            $table->foreignId('school_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('reported_status', 20)->nullable();
            // processed, unmatched, rejected, ignored
            $table->string('status', 20);
            $table->boolean('signature_valid')->default(false);
            $table->string('error', 255)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('occurred_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['sms_message_id', 'created_at']);
        });

        Schema::table('sms_wallets', function (Blueprint $table) {
            $table->integer('included_balance')->default(0)->after('balance');
        });

        Schema::table('sms_wallet_transactions', function (Blueprint $table) {
            // The part of "credits" that moved the included-allowance bucket (the rest moved purchased credits).
            $table->integer('included_credits')->default(0)->after('credits');
        });

        // Existing allowance entries are entirely included credits; nothing was consumed before this phase.
        DB::table('sms_wallet_transactions')->where('type', 'allowance')->update(['included_credits' => DB::raw('credits')]);
        DB::statement('UPDATE sms_wallets w SET included_balance = (SELECT COALESCE(SUM(t.included_credits), 0) FROM sms_wallet_transactions t WHERE t.sms_wallet_id = w.id)');

        Schema::table('addons', function (Blueprint $table) {
            $table->unsignedInteger('max_per_purchase')->nullable()->after('unit_quantity');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE sms_wallets ADD CONSTRAINT sms_wallets_included_check CHECK (included_balance >= 0 AND included_balance <= balance)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE sms_wallets DROP CONSTRAINT sms_wallets_included_check');
        }

        Schema::table('addons', fn (Blueprint $table) => $table->dropColumn('max_per_purchase'));
        Schema::table('sms_wallet_transactions', fn (Blueprint $table) => $table->dropColumn('included_credits'));
        Schema::table('sms_wallets', fn (Blueprint $table) => $table->dropColumn('included_balance'));
        Schema::dropIfExists('sms_delivery_events');
        Schema::dropIfExists('sms_messages');
        Schema::dropIfExists('sms_batches');
        Schema::dropIfExists('sms_providers');
    }
};

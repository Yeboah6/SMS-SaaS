<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Platform-wide commercial catalogue: plans, add-ons, their prices and feature entitlements.
 * None of these tables is school-owned. Prices are deliberately not seeded (see docs/09-saas-subscriptions).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_plans', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('code', 30)->unique();
            $table->string('name', 100);
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            // NULL with has_custom_capacity = custom (Enterprise): set per subscription by the platform.
            $table->unsignedInteger('base_student_capacity')->nullable();
            $table->boolean('has_custom_capacity')->default(false);
            // NULL = not configured yet (no allowance is allocated until it is).
            $table->unsignedInteger('sms_allowance_per_term')->nullable();
            $table->unsignedInteger('storage_quota_mb')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'sort_order']);
        });

        Schema::create('addons', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('code', 40)->unique();
            $table->string('name', 100);
            $table->text('description')->nullable();
            $table->string('type', 30);
            // Students per block, SMS credits per package, MB per unit. NULL for services.
            $table->unsignedInteger('unit_quantity')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['type', 'is_active']);
        });

        // Price history for plans and add-ons. A price is never edited: a change supersedes the current row.
        Schema::create('prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_plan_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('addon_id')->nullable()->constrained()->restrictOnDelete();
            // monthly | termly | annual for plans and recurring add-ons, one_time for one-time add-ons.
            $table->string('billing_frequency', 20);
            $table->char('currency', 3);
            $table->decimal('amount', 12, 2);
            // Annual plan prices are derived from the monthly price (10% annual discount).
            $table->boolean('is_derived')->default(false);
            $table->dateTime('effective_from');
            $table->timestamp('superseded_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // Only the current (not superseded) row takes part in uniqueness.
            $table->unsignedBigInteger('current_plan_id')->virtualAs('IF(superseded_at IS NULL, subscription_plan_id, NULL)')->nullable();
            $table->unsignedBigInteger('current_addon_id')->virtualAs('IF(superseded_at IS NULL, addon_id, NULL)')->nullable();
            $table->unique(['current_plan_id', 'billing_frequency', 'currency'], 'prices_current_plan_unique');
            $table->unique(['current_addon_id', 'billing_frequency', 'currency'], 'prices_current_addon_unique');
            $table->index(['subscription_plan_id', 'billing_frequency', 'effective_from'], 'prices_plan_history_index');
            $table->index(['addon_id', 'billing_frequency', 'effective_from'], 'prices_addon_history_index');
        });

        Schema::create('plan_features', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_plan_id')->constrained()->restrictOnDelete();
            $table->string('feature_key', 60);
            $table->timestamps();

            $table->unique(['subscription_plan_id', 'feature_key'], 'plan_features_plan_feature_unique');
            $table->index('feature_key');
        });

        // Which add-ons may be bought on which plan.
        Schema::create('plan_addons', function (Blueprint $table) {
            $table->foreignId('subscription_plan_id')->constrained()->restrictOnDelete();
            $table->foreignId('addon_id')->constrained()->restrictOnDelete();
            $table->timestamps();

            $table->primary(['subscription_plan_id', 'addon_id']);
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE prices ADD CONSTRAINT prices_owner_check CHECK ((subscription_plan_id IS NULL) <> (addon_id IS NULL))');
            DB::statement('ALTER TABLE prices ADD CONSTRAINT prices_amount_check CHECK (amount > 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_addons');
        Schema::dropIfExists('plan_features');
        Schema::dropIfExists('prices');
        Schema::dropIfExists('addons');
        Schema::dropIfExists('subscription_plans');
    }
};

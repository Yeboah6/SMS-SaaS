<?php

namespace App\Models\Subscriptions;

use App\Enums\Subscriptions\BillingFrequency;
use App\Enums\Subscriptions\SubscriptionStatus;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Platform\School;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A school's subscription (one per school). Nothing is mass-assignable: every change goes through the
 * subscription services, which record history, audit and notifications.
 */
class SchoolSubscription extends Model
{
    use BelongsToSchool, HasUlids;

    protected $guarded = ['*'];

    /**
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'billing_frequency' => BillingFrequency::class,
            'price_amount' => 'decimal:2',
            'price_override' => 'decimal:2',
            'plan_snapshot' => 'array',
            'student_capacity_override' => 'integer',
            'sms_allowance_override' => 'integer',
            'storage_quota_override_mb' => 'integer',
            'trial_started_at' => 'datetime',
            'trial_ends_at' => 'datetime',
            'current_period_start' => 'datetime',
            'current_period_end' => 'datetime',
            'activated_at' => 'datetime',
            'past_due_at' => 'datetime',
            'grace_ends_at' => 'datetime',
            'cancel_at_period_end' => 'boolean',
            'cancellation_requested_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'expired_at' => 'datetime',
            'suspended_at' => 'datetime',
            'status_before_suspension' => SubscriptionStatus::class,
        ];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id');
    }

    public function price(): BelongsTo
    {
        return $this->belongsTo(Price::class);
    }

    public function periods(): HasMany
    {
        return $this->hasMany(SubscriptionPeriod::class);
    }

    public function changes(): HasMany
    {
        return $this->hasMany(SubscriptionChange::class);
    }

    public function billingActions(): HasMany
    {
        return $this->hasMany(SubscriptionBillingAction::class);
    }

    public function addons(): HasMany
    {
        return $this->hasMany(SubscriptionAddon::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(SubscriptionEvent::class);
    }

    public function isTrial(): bool
    {
        return $this->status === SubscriptionStatus::Trial;
    }

    public function hasUsedTrial(): bool
    {
        return $this->trial_started_at !== null;
    }

    /**
     * Phase 13.1. The storage allowance in MB before add-ons: the school's negotiated storage, otherwise its plan's
     * (a trial uses the plan it was started on). Null when none is configured, which never means unlimited: uploads are
     * refused until the platform sets one (SchoolStorageUsage).
     */
    public function baseStorageMb(): ?int
    {
        if ($this->storage_quota_override_mb !== null) {
            return $this->storage_quota_override_mb;
        }

        $planStorage = $this->relationLoaded('plan')
            ? $this->plan?->storage_quota_mb
            : SubscriptionPlan::query()->whereKey($this->subscription_plan_id)->value('storage_quota_mb');

        return $planStorage === null ? null : (int) $planStorage;
    }
}

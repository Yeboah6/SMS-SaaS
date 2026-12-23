<?php

namespace App\Models\Subscriptions;

use App\Enums\Subscriptions\BillingFrequency;
use App\Enums\Subscriptions\SubscriptionChangeStatus;
use App\Enums\Subscriptions\SubscriptionChangeType;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A requested plan change: an upgrade waiting for payment, or a downgrade scheduled for the next renewal. */
class SubscriptionChange extends Model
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
            'type' => SubscriptionChangeType::class,
            'status' => SubscriptionChangeStatus::class,
            'billing_frequency' => BillingFrequency::class,
            'effective_at' => 'datetime',
            'prorated_amount' => 'decimal:2',
            'proration' => 'array',
            'last_blocked_at' => 'datetime',
            'applied_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function fromPlan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'from_plan_id');
    }

    public function toPlan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'to_plan_id');
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(SchoolSubscription::class, 'school_subscription_id');
    }

    public function billingAction(): BelongsTo
    {
        return $this->belongsTo(SubscriptionBillingAction::class, 'billing_action_id');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', [SubscriptionChangeStatus::PendingPayment->value, SubscriptionChangeStatus::Scheduled->value]);
    }
}

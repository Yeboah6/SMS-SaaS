<?php

namespace App\Models\Subscriptions;

use App\Enums\Subscriptions\AddonType;
use App\Enums\Subscriptions\BillingFrequency;
use App\Enums\Subscriptions\FulfilmentStatus;
use App\Enums\Subscriptions\SubscriptionAddonStatus;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An add-on bought by a school. Becomes active only after a verified payment confirmation. */
class SubscriptionAddon extends Model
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
            'type' => AddonType::class,
            'quantity' => 'integer',
            'units' => 'integer',
            'unit_price' => 'decimal:2',
            'amount' => 'decimal:2',
            'billing_frequency' => BillingFrequency::class,
            'addon_snapshot' => 'array',
            'status' => SubscriptionAddonStatus::class,
            'fulfilment_status' => FulfilmentStatus::class,
            'activated_at' => 'datetime',
            'expires_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function addon(): BelongsTo
    {
        return $this->belongsTo(Addon::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(SchoolSubscription::class, 'school_subscription_id');
    }

    public function billingAction(): BelongsTo
    {
        return $this->belongsTo(SubscriptionBillingAction::class, 'billing_action_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', SubscriptionAddonStatus::Active->value);
    }

    public function scopeOfType(Builder $query, AddonType $type): Builder
    {
        return $query->where('type', $type->value);
    }
}

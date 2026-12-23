<?php

namespace App\Models\Subscriptions;

use App\Enums\Subscriptions\BillingActionStatus;
use App\Enums\Subscriptions\BillingActionType;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Platform\School;
use App\Support\Money;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An amount due, waiting for the payment layer. Only PaymentOutcomeReceiver may mark it paid, and only from a
 * verified payment event: no browser request can do it.
 */
class SubscriptionBillingAction extends Model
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
            'type' => BillingActionType::class,
            'status' => BillingActionStatus::class,
            'amount' => 'decimal:2',
            'payload' => 'array',
            'due_at' => 'datetime',
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'failure_count' => 'integer',
            'last_failed_at' => 'datetime',
        ];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(SchoolSubscription::class, 'school_subscription_id');
    }

    public function money(): Money
    {
        return Money::of($this->amount, $this->currency);
    }

    public function isPending(): bool
    {
        return $this->status === BillingActionStatus::Pending;
    }
}

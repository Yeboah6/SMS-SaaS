<?php

namespace App\Models\Payments;

use App\Enums\Payments\PaymentPurpose;
use App\Enums\Payments\PaymentStatus;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Platform\School;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Models\User;
use App\Support\Money;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * The obligation to pay one invoice. Each provider checkout is a PaymentAttempt; the payment becomes successful only
 * after the provider transaction has been verified server-side.
 */
class Payment extends Model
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
            'purpose' => PaymentPurpose::class,
            'status' => PaymentStatus::class,
            'amount' => 'decimal:2',
            'refunded_amount' => 'decimal:2',
            'metadata' => 'array',
            'paid_at' => 'datetime',
            'failed_at' => 'datetime',
            'fulfilled_at' => 'datetime',
            'last_verified_at' => 'datetime',
            'reviewed_at' => 'datetime',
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

    public function billingAction(): BelongsTo
    {
        return $this->belongsTo(SubscriptionBillingAction::class, 'subscription_billing_action_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(PaymentAttempt::class)->orderBy('attempt_number');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    public function receipt(): HasOne
    {
        return $this->hasOne(Receipt::class);
    }

    public function initiator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by');
    }

    public function money(): Money
    {
        return Money::of($this->amount, $this->currency);
    }

    public function refundable(): Money
    {
        return $this->money()->minus(Money::of($this->refunded_amount, $this->currency));
    }

    public function needsReview(): bool
    {
        return $this->review_status === 'review';
    }
}

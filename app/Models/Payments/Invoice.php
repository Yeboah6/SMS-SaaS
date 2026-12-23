<?php

namespace App\Models\Payments;

use App\Enums\Payments\InvoiceStatus;
use App\Enums\Payments\PaymentPurpose;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Platform\School;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Support\Money;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** An amount owed by a school, issued for a Phase 6 billing action. Marked paid only from a verified payment. */
class Invoice extends Model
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
            'status' => InvoiceStatus::class,
            'amount' => 'decimal:2',
            'amount_paid' => 'decimal:2',
            'issued_at' => 'datetime',
            'due_at' => 'datetime',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'overdue_notified_at' => 'datetime',
            'snapshot' => 'array',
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

    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class);
    }

    public function receipt(): HasOne
    {
        return $this->hasOne(Receipt::class);
    }

    public function money(): Money
    {
        return Money::of($this->amount, $this->currency);
    }
}

<?php

namespace App\Models\Finance;

use App\Enums\Finance\FeeRefundChannel;
use App\Enums\Finance\FeeRefundStatus;
use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money handed back to a payer from a payment, with the reason. Paid back by the school it is completed when recorded;
 * through the payment provider it awaits confirmation (with the provider's refund reference) and changes no balance
 * until then (Phase 11.1). Only completed refunds count anywhere money is added up.
 */
class FeeRefund extends Model
{
    use BelongsToSchool, HasUlids;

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
            'amount' => 'decimal:2',
            'refunded_on' => 'date',
            'channel' => FeeRefundChannel::class,
            'status' => FeeRefundStatus::class,
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function scopeCompleted(Builder $query): Builder
    {
        return $query->where('status', FeeRefundStatus::Completed->value);
    }

    public function scopeAwaitingProvider(Builder $query): Builder
    {
        return $query->where('status', FeeRefundStatus::AwaitingProvider->value);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(FeePayment::class, 'fee_payment_id');
    }

    public function method(): BelongsTo
    {
        return $this->belongsTo(SchoolPaymentMethod::class, 'school_payment_method_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}

<?php

namespace App\Models\Finance;

use App\Enums\Finance\FeePaymentSource;
use App\Enums\Finance\FeePaymentStatus;
use App\Enums\Finance\PaymentMethodType;
use App\Models\Concerns\BelongsToSchool;
use App\Models\People\Student;
use App\Models\User;
use App\Support\Money;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Money received for a student, allocated to their invoices. Never edited or deleted once confirmed. */
class FeePayment extends Model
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
            'source' => FeePaymentSource::class,
            'status' => FeePaymentStatus::class,
            'method_type' => PaymentMethodType::class,
            'amount' => 'decimal:2',
            'refunded_amount' => 'decimal:2',
            'payment_date' => 'date',
            'reversed_at' => 'datetime',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class)->withTrashed();
    }

    public function method(): BelongsTo
    {
        return $this->belongsTo(SchoolPaymentMethod::class, 'school_payment_method_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(FeePaymentAllocation::class)->orderBy('id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(FeeRefund::class)->orderBy('id');
    }

    public function checkout(): HasOne
    {
        return $this->hasOne(FeeCheckout::class);
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function reverser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }

    /** What a reversal took back: the amount less any refunds made before it. */
    public function netAmountBeforeReversal(string $currency): Money
    {
        return Money::of($this->amount, $currency)->minus(Money::of($this->refunded_amount, $currency));
    }

    /** What the payment still covers: nothing once reversed, otherwise the amount less refunds. */
    public function netAmount(): Money
    {
        if ($this->status === FeePaymentStatus::Reversed) {
            return Money::zero($this->currency);
        }

        return Money::of($this->amount, $this->currency)->minus(Money::of($this->refunded_amount, $this->currency));
    }
}

<?php

namespace App\Models\Finance;

use App\Models\Concerns\BelongsToSchool;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The part of a payment applied to one invoice. Kept after refunds and reversals, which are recorded on it. */
class FeePaymentAllocation extends Model
{
    use BelongsToSchool;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'refunded_amount' => 'decimal:2', 'reversed_at' => 'datetime'];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(FeePayment::class, 'fee_payment_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(FeeInvoice::class, 'fee_invoice_id');
    }

    /** What this allocation still pays on the invoice. */
    public function effective(string $currency): Money
    {
        if ($this->reversed_at !== null) {
            return Money::zero($currency);
        }

        return Money::of($this->amount, $currency)->minus(Money::of($this->refunded_amount, $currency));
    }
}

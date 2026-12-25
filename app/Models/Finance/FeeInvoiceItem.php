<?php

namespace App\Models\Finance;

use App\Enums\Finance\FeeInvoiceItemKind;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A line of an invoice. Discount and scholarship lines are negative and point at the fee line they reduce. */
class FeeInvoiceItem extends Model
{
    use BelongsToSchool;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['kind' => FeeInvoiceItemKind::class, 'unit_amount' => 'decimal:2', 'amount' => 'decimal:2', 'is_mandatory' => 'boolean'];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(FeeInvoice::class, 'fee_invoice_id');
    }

    public function structure(): BelongsTo
    {
        return $this->belongsTo(FeeStructure::class, 'fee_structure_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(FeeCategory::class, 'fee_category_id');
    }

    public function discount(): BelongsTo
    {
        return $this->belongsTo(Discount::class);
    }

    public function studentScholarship(): BelongsTo
    {
        return $this->belongsTo(StudentScholarship::class);
    }
}

<?php

namespace App\Enums\Finance;

use App\Enums\Concerns\HasLabels;

/** Overdue is not stored: an issued or partially paid invoice is overdue once its due date has passed. */
enum FeeInvoiceStatus: string
{
    use HasLabels;

    case Issued = 'issued';
    case PartiallyPaid = 'partially_paid';
    case Paid = 'paid';
    case Cancelled = 'cancelled';

    /** Something is still owed (or could be). */
    public function isOpen(): bool
    {
        return in_array($this, [self::Issued, self::PartiallyPaid], true);
    }

    /**
     * @return array<int, string>
     */
    public static function openValues(): array
    {
        return [self::Issued->value, self::PartiallyPaid->value];
    }
}

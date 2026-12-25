<?php

namespace App\Enums\Finance;

use App\Enums\Concerns\HasLabels;

/** Fee: from a fee structure. Charge: an authorised additional charge. Item: an inventory sale line. */
enum FeeInvoiceItemKind: string
{
    use HasLabels;

    case Fee = 'fee';
    case Charge = 'charge';
    case Item = 'item';
    case Discount = 'discount';
    case Scholarship = 'scholarship';

    public function isReduction(): bool
    {
        return $this === self::Discount || $this === self::Scholarship;
    }
}

<?php

namespace App\Enums\Finance;

use App\Enums\Concerns\HasLabels;

enum FeeInvoiceKind: string
{
    use HasLabels;

    case Fees = 'fees';
    case Additional = 'additional';
    case Sale = 'sale';

    public function label(): string
    {
        return match ($this) {
            self::Fees => 'School fees',
            self::Additional => 'Additional charge',
            self::Sale => 'Inventory sale',
        };
    }
}

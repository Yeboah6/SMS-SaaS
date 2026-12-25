<?php

namespace App\Enums\Finance;

use App\Enums\Concerns\HasLabels;

/** How a discount or scholarship reduces a fee: a fixed amount or a percentage of the fee. */
enum ReductionType: string
{
    use HasLabels;

    case Fixed = 'fixed';
    case Percentage = 'percentage';

    public function label(): string
    {
        return match ($this) {
            self::Fixed => 'Fixed amount',
            self::Percentage => 'Percentage',
        };
    }
}

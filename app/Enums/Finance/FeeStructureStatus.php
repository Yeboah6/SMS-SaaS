<?php

namespace App\Enums\Finance;

use App\Enums\Concerns\HasLabels;

/** Draft: being prepared, not billed. Active: can be invoiced. Inactive: kept for history, not billed again. */
enum FeeStructureStatus: string
{
    use HasLabels;

    case Draft = 'draft';
    case Active = 'active';
    case Inactive = 'inactive';
}

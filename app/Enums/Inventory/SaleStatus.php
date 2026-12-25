<?php

namespace App\Enums\Inventory;

use App\Enums\Concerns\HasLabels;

enum SaleStatus: string
{
    use HasLabels;

    case Completed = 'completed';
    case Voided = 'voided';
}

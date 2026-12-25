<?php

namespace App\Enums\Inventory;

use App\Enums\Concerns\HasLabels;

/** Stock increases only when a draft purchase is received; a received purchase cannot be changed. */
enum PurchaseStatus: string
{
    use HasLabels;

    case Draft = 'draft';
    case Received = 'received';
    case Cancelled = 'cancelled';
}

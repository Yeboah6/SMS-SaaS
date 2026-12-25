<?php

namespace App\Enums\Finance;

use App\Enums\Concerns\HasLabels;

/** Review: the provider confirmed the money but it could not be applied (amount mismatch or balances changed). */
enum FeeCheckoutStatus: string
{
    use HasLabels;

    case Initializing = 'initializing';
    case Pending = 'pending';
    case Successful = 'successful';
    case Failed = 'failed';
    case Expired = 'expired';
    case Review = 'review';

    public function isFinal(): bool
    {
        return in_array($this, [self::Successful, self::Failed, self::Expired, self::Review], true);
    }
}

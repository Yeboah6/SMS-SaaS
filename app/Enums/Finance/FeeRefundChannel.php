<?php

namespace App\Enums\Finance;

use App\Enums\Concerns\HasLabels;

/**
 * Phase 11.1. How the money of a refund goes back: paid out by the school itself (cash, Mobile Money, bank transfer,
 * cheque…), or returned by the payment provider for an online payment. The application never calls a provider's
 * refund API; a provider refund is made by the school in the provider's dashboard and then confirmed here.
 */
enum FeeRefundChannel: string
{
    use HasLabels;

    case School = 'school';
    case Provider = 'provider';

    public function label(): string
    {
        return match ($this) {
            self::School => 'Paid back by the school',
            self::Provider => 'Through the payment provider',
        };
    }
}

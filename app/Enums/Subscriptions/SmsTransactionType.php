<?php

namespace App\Enums\Subscriptions;

/** Entries in the SMS wallet ledger. Credits are positive, debits negative. */
enum SmsTransactionType: string
{
    /** The plan's included allowance for one academic term. */
    case Allowance = 'allowance';
    /** Purchased SMS credits (after a confirmed payment). */
    case TopUp = 'top_up';
    /** Messages sent (Phase 13). */
    case Consumption = 'consumption';
    /** Credits that lapsed. */
    case Expiry = 'expiry';
    /** Manual correction by the platform. */
    case Adjustment = 'adjustment';

    public function isIncluded(): bool
    {
        return $this === self::Allowance;
    }
}

<?php

namespace App\Enums\Subscriptions;

/** Entries in the SMS wallet ledger. Credits are positive, debits negative. */
enum SmsTransactionType: string
{
    /** The plan's included allowance for one academic term. */
    case Allowance = 'allowance';
    /** Purchased SMS credits (after a confirmed payment). */
    case TopUp = 'top_up';
    /** Messages sent (Phase 13): charged when the message is handed to the provider. */
    case Consumption = 'consumption';
    /** Phase 13: credits returned because the provider refused a message or could not be reached. */
    case Refund = 'refund';
    /** Credits that lapsed. */
    case Expiry = 'expiry';
    /** Manual correction by the platform. */
    case Adjustment = 'adjustment';

    public function isIncluded(): bool
    {
        return $this === self::Allowance;
    }

    public function label(): string
    {
        return match ($this) {
            self::Allowance => 'Included allowance',
            self::TopUp => 'Purchased credits',
            self::Consumption => 'Messages sent',
            self::Refund => 'Returned credits',
            self::Expiry => 'Allowance expired',
            self::Adjustment => 'Adjustment',
        };
    }
}

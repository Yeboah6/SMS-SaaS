<?php

namespace App\Enums\Finance;

use App\Enums\Concerns\HasLabels;

/** A payment is confirmed when recorded (or verified with the provider) and is never edited or deleted afterwards. */
enum FeePaymentStatus: string
{
    use HasLabels;

    case Confirmed = 'confirmed';
    case PartiallyRefunded = 'partially_refunded';
    case Refunded = 'refunded';
    case Reversed = 'reversed';

    /**
     * Statuses whose money still counts as collected (less any refunds).
     *
     * @return array<int, string>
     */
    public static function countedValues(): array
    {
        return [self::Confirmed->value, self::PartiallyRefunded->value, self::Refunded->value];
    }
}

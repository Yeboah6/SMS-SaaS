<?php

namespace App\Enums\Finance;

use App\Enums\Concerns\HasLabels;

/**
 * Phase 11.1. A refund the school pays out itself is completed when it is recorded. A refund made through the payment
 * provider is only recorded in the application: it waits for someone to confirm, with the provider's refund
 * reference, that the provider has actually returned the money, and changes no balance until then. A refund still
 * awaiting the provider can be cancelled (it never happened); a completed one cannot.
 */
enum FeeRefundStatus: string
{
    use HasLabels;

    case Completed = 'completed';
    case AwaitingProvider = 'awaiting_provider';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Completed => 'Completed',
            self::AwaitingProvider => 'Awaiting the provider',
            self::Cancelled => 'Cancelled',
        };
    }
}

<?php

namespace App\Enums\Payments;

enum WebhookEventStatus: string
{
    case Received = 'received';
    case Processing = 'processing';
    case Processed = 'processed';
    /** Valid, but not an event this application acts on. */
    case Ignored = 'ignored';
    /** Valid, but no internal payment or refund has this reference. */
    case Unmatched = 'unmatched';
    /** Signature or structure invalid; never processed. */
    case Rejected = 'rejected';
    case Failed = 'failed';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $s): string => $s->value, self::cases());
    }
}

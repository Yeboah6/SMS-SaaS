<?php

namespace App\Enums\Payments;

enum PaymentAttemptStatus: string
{
    /** Created locally; the provider has not answered yet. */
    case Initializing = 'initializing';
    /** Checkout created with the provider; the customer has not finished (or the result is not final). */
    case Pending = 'pending';
    case Successful = 'successful';
    case Failed = 'failed';
    /** The checkout was abandoned or timed out; a new attempt may be started. */
    case Expired = 'expired';
    /** The request may or may not have reached the provider. Must be verified before another attempt. */
    case Unknown = 'unknown';

    /** Another attempt may only start once every earlier attempt is final. */
    public function isFinal(): bool
    {
        return in_array($this, [self::Successful, self::Failed, self::Expired], true);
    }
}

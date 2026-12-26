<?php

namespace App\Services\Sms\Data;

/** Phase 13. One message to hand to a provider. $reference is our message id, unique per message. */
final class SmsPayload
{
    public function __construct(
        public readonly string $to,
        public readonly string $body,
        public readonly ?string $senderId,
        public readonly string $reference,
    ) {}
}

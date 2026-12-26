<?php

namespace App\Services\Sms\Data;

use App\Enums\Sms\SmsDeliveryStatus;

/**
 * Phase 13. The provider's answer to one message, normalised. "Accepted" means the provider took the message for
 * delivery; it is not a delivery confirmation (a provider may include an immediate delivery status, which is kept).
 */
final class SmsSubmission
{
    private function __construct(
        public readonly bool $accepted,
        public readonly ?string $providerMessageId,
        public readonly ?string $error,
        public readonly bool $retryable,
        public readonly ?SmsDeliveryStatus $deliveryStatus,
    ) {}

    public static function accepted(string $providerMessageId, ?SmsDeliveryStatus $deliveryStatus = null): self
    {
        return new self(true, mb_substr($providerMessageId, 0, 120), null, false, $deliveryStatus);
    }

    /** The provider refused the message (invalid number, blocked sender, bad request): sending again will not help. */
    public static function rejected(string $error): self
    {
        return new self(false, null, mb_substr($error, 0, 250), false, null);
    }

    /** The provider could not be reached or asked us to try later (timeout, connection error, 5xx, rate limit). */
    public static function failed(string $error, bool $retryable = true): self
    {
        return new self(false, null, mb_substr($error, 0, 250), $retryable, null);
    }
}

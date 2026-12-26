<?php

namespace App\Services\Sms\Data;

use App\Enums\Sms\SmsDeliveryStatus;
use Carbon\CarbonImmutable;

/** Phase 13. One delivery status for one provider message id, from a webhook or a status query. */
final class SmsDeliveryReport
{
    public function __construct(
        public readonly string $providerMessageId,
        public readonly SmsDeliveryStatus $status,
        public readonly ?string $eventId = null,
        public readonly ?CarbonImmutable $occurredAt = null,
        public readonly ?string $error = null,
    ) {}
}

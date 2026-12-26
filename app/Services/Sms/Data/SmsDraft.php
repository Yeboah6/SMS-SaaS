<?php

namespace App\Services\Sms\Data;

use App\Enums\Communication\MessageCategory;
use App\Enums\Sms\SmsRecipientType;
use App\Models\Communication\NotificationDelivery;
use App\Models\Sms\SmsBatch;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Phase 13. A text to queue for one recipient (see SmsDispatcher::queue). */
final class SmsDraft
{
    public function __construct(
        public readonly ?string $phone,
        public readonly SmsRecipientType $recipientType,
        public readonly ?int $recipientId,
        public readonly ?string $recipientName,
        public readonly MessageCategory $category,
        public readonly string $event,
        public readonly string $body,
        public readonly ?string $dedupeKey = null,
        public readonly ?Model $source = null,
        public readonly ?User $user = null,
        public readonly ?SmsBatch $batch = null,
        public readonly ?NotificationDelivery $delivery = null,
        public readonly ?User $createdBy = null,
    ) {}
}

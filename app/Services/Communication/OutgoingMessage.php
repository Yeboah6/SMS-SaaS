<?php

namespace App\Services\Communication;

use App\Enums\Communication\CommunicationChannel;
use App\Enums\Communication\MessageCategory;
use Illuminate\Database\Eloquent\Model;

/**
 * Phase 12. What a school message is (not its wording, which is rendered per recipient). The dedupe key, when given,
 * makes the message reach each recipient at most once per channel, however often it is sent (retries, double clicks,
 * repeated events).
 */
final class OutgoingMessage
{
    public function __construct(
        public readonly MessageCategory $category,
        public readonly string $event,
        public readonly ?string $url = null,
        public readonly ?string $actionText = null,
        public readonly ?string $dedupeKey = null,
        public readonly ?Model $source = null,
        /** 'parent' when the message goes to guardians, so the school's parent channels apply. */
        public readonly ?string $audience = null,
        /** @var array<int, CommunicationChannel>|null limits the channels (null: whatever the settings allow) */
        public readonly ?array $channels = null,
    ) {}
}

<?php

namespace App\Enums\Sms;

use App\Enums\Concerns\HasLabels;

/**
 * Phase 13. Where one text message is on its way out. "Submitted" means the provider ACCEPTED it, which is not proof
 * of delivery: delivery is tracked separately (SmsDeliveryStatus) and only a provider delivery report changes it.
 * "Failed" means the provider refused it or could not be reached after every attempt (its credits are returned);
 * "skipped" means it was never sent (no usable number, not enough credits, SMS not available), with the reason.
 */
enum SmsMessageStatus: string
{
    use HasLabels;

    case Queued = 'queued';
    case Sending = 'sending';
    case Submitted = 'submitted';
    case Failed = 'failed';
    case Skipped = 'skipped';

    public function isFinal(): bool
    {
        return in_array($this, [self::Submitted, self::Failed, self::Skipped], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Submitted => 'Accepted by provider',
            default => ucfirst($this->value),
        };
    }
}

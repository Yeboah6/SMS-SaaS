<?php

namespace App\Enums\Sms;

use App\Enums\Concerns\HasLabels;

/**
 * Phase 13. What a provider has reported about an accepted message. "Pending" until a report arrives; "unknown" when
 * the provider gives no delivery reports, or none arrived in time. Only a verified delivery report sets "delivered".
 */
enum SmsDeliveryStatus: string
{
    use HasLabels;

    case Pending = 'pending';
    case Delivered = 'delivered';
    case Undelivered = 'undelivered';
    case Expired = 'expired';
    case Unknown = 'unknown';

    /** A final report: later reports for the same message are kept as history but do not change it. */
    public function isFinal(): bool
    {
        return in_array($this, [self::Delivered, self::Undelivered, self::Expired], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Waiting for report',
            self::Unknown => 'Not reported',
            default => ucfirst($this->value),
        };
    }
}

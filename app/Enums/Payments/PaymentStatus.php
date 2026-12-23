<?php

namespace App\Enums\Payments;

/** Application payment statuses. Provider-specific statuses are translated into these inside each gateway only. */
enum PaymentStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Successful = 'successful';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
    case Reversed = 'reversed';
    case PartiallyRefunded = 'partially_refunded';
    case Refunded = 'refunded';

    /** Money was received (possibly partly returned since). */
    public function isPaid(): bool
    {
        return in_array($this, [self::Successful, self::PartiallyRefunded, self::Refunded], true);
    }

    /** The provider has not given a final answer yet. */
    public function isOpen(): bool
    {
        return in_array($this, [self::Pending, self::Processing], true);
    }

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $s): string => $s->value, self::cases());
    }
}

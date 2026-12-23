<?php

namespace App\Enums\Payments;

enum InvoiceStatus: string
{
    case Issued = 'issued';
    /** A payment for it is in progress with a provider. */
    case Pending = 'pending';
    case Paid = 'paid';
    case Overdue = 'overdue';
    case Cancelled = 'cancelled';

    public function isPayable(): bool
    {
        return in_array($this, [self::Issued, self::Pending, self::Overdue], true);
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $s): string => $s->value, self::cases());
    }
}

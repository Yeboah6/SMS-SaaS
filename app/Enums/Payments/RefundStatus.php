<?php

namespace App\Enums\Payments;

enum RefundStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Processed = 'processed';
    case Failed = 'failed';

    public function isOpen(): bool
    {
        return in_array($this, [self::Pending, self::Processing], true);
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $s): string => $s->value, self::cases());
    }
}

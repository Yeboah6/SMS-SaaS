<?php

namespace App\Enums\Finance;

use App\Enums\Concerns\HasLabels;

/** Only approved expenses count in reports. Void: an approved expense withdrawn with a reason (kept for history). */
enum ExpenseStatus: string
{
    use HasLabels;

    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Void = 'void';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Awaiting approval',
            self::Approved => 'Approved',
            self::Rejected => 'Rejected',
            self::Void => 'Void',
        };
    }
}

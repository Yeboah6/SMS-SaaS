<?php

namespace App\Enums\Finance;

use App\Enums\Concerns\HasLabels;

/** Discounts and scholarship awards: only approved ones reduce invoices. Revoked ones stop applying to new invoices. */
enum ApprovalStatus: string
{
    use HasLabels;

    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Revoked = 'revoked';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Awaiting approval',
            self::Approved => 'Approved',
            self::Rejected => 'Rejected',
            self::Revoked => 'Revoked',
        };
    }
}

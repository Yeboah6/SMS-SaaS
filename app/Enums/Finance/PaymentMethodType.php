<?php

namespace App\Enums\Finance;

use App\Enums\Concerns\HasLabels;

/** The kind of a school payment method. The school names its methods; the type decides how they behave. */
enum PaymentMethodType: string
{
    use HasLabels;

    case Cash = 'cash';
    case MobileMoney = 'mobile_money';
    case BankTransfer = 'bank_transfer';
    case Cheque = 'cheque';
    case Online = 'online';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'Cash',
            self::MobileMoney => 'Mobile Money',
            self::BankTransfer => 'Bank transfer',
            self::Cheque => 'Cheque',
            self::Online => 'Online payment',
            self::Other => 'Other',
        };
    }

    /** Whether a transaction reference is asked for by default. */
    public function needsReference(): bool
    {
        return in_array($this, [self::MobileMoney, self::BankTransfer, self::Cheque, self::Online], true);
    }
}

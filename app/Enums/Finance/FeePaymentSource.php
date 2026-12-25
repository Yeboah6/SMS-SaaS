<?php

namespace App\Enums\Finance;

use App\Enums\Concerns\HasLabels;

enum FeePaymentSource: string
{
    use HasLabels;

    case Counter = 'counter';
    case Online = 'online';
    case Sale = 'sale';

    public function label(): string
    {
        return match ($this) {
            self::Counter => 'Recorded by staff',
            self::Online => 'Online checkout',
            self::Sale => 'Inventory sale',
        };
    }
}

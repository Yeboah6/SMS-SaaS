<?php

namespace App\Models\Finance;

use App\Enums\Finance\PaymentMethodType;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/** A way the school receives or pays money (cash, a Mobile Money number, a bank account, ...). */
class SchoolPaymentMethod extends Model
{
    use BelongsToSchool;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['type' => PaymentMethodType::class, 'requires_reference' => 'boolean', 'is_active' => 'boolean'];
    }
}

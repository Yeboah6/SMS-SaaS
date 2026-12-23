<?php

namespace App\Models\Payments;

use App\Enums\Payments\WebhookEventStatus;
use Illuminate\Database\Eloquent\Model;

/** A received provider webhook (platform-owned). Holds normalised, non-secret fields only, never raw credentials. */
class PaymentWebhookEvent extends Model
{
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => WebhookEventStatus::class,
            'signature_valid' => 'boolean',
            'summary' => 'array',
            'attempts' => 'integer',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }
}

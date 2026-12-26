<?php

namespace App\Models\Sms;

use App\Enums\Sms\SmsDeliveryStatus;
use App\Enums\Sms\SmsEventStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 13. One delivery report received from a provider (platform-owned: reports arrive without a school). Kept
 * whatever happened to it, so the delivery history of a message and every rejected or unmatched report can be
 * inspected. Holds no message text and no full request.
 */
class SmsDeliveryEvent extends Model
{
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SmsEventStatus::class,
            'reported_status' => SmsDeliveryStatus::class,
            'signature_valid' => 'boolean',
            'occurred_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(SmsMessage::class, 'sms_message_id');
    }
}

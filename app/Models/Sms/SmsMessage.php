<?php

namespace App\Models\Sms;

use App\Enums\Communication\MessageCategory;
use App\Enums\Sms\SmsDeliveryStatus;
use App\Enums\Sms\SmsEncoding;
use App\Enums\Sms\SmsMessageStatus;
use App\Enums\Sms\SmsRecipientType;
use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Phase 13. One text to one telephone number. The text is encrypted at rest and shown only to holders of sms.send;
 * the log screens show the category, recipient, status and credits. Status rules: see SmsMessageStatus and
 * SmsDeliveryStatus.
 */
class SmsMessage extends Model
{
    use BelongsToSchool, HasUlids;

    protected $guarded = ['*'];

    protected $hidden = ['body'];

    /**
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => MessageCategory::class,
            'recipient_type' => SmsRecipientType::class,
            'status' => SmsMessageStatus::class,
            'delivery_status' => SmsDeliveryStatus::class,
            'encoding' => SmsEncoding::class,
            'body' => 'encrypted',
            'segments' => 'integer',
            'credits' => 'integer',
            'attempts' => 'integer',
            'charged_credits' => 'integer',
            'refunded_credits' => 'integer',
            'queued_at' => 'datetime',
            'submitted_at' => 'datetime',
            'delivered_at' => 'datetime',
            'failed_at' => 'datetime',
            'delivery_checked_at' => 'datetime',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(SmsBatch::class, 'sms_batch_id');
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(SmsProvider::class, 'sms_provider_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(SmsDeliveryEvent::class);
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    /** The number with the middle digits hidden, for lists. */
    public function maskedPhone(): string
    {
        $p = (string) $this->phone;

        return strlen($p) > 7 ? substr($p, 0, 4).str_repeat('•', strlen($p) - 7).substr($p, -3) : $p;
    }
}

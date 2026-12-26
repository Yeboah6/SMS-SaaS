<?php

namespace App\Models\Communication;

use App\Enums\Communication\CommunicationChannel;
use App\Enums\Communication\DeliveryStatus;
use App\Enums\Communication\MessageCategory;
use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Phase 12. The outcome of one message to one person through one channel. Holds the subject only, never the message
 * body or anything sensitive, and the error text of a failure (shortened).
 */
class NotificationDelivery extends Model
{
    use BelongsToSchool;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => CommunicationChannel::class,
            'category' => MessageCategory::class,
            'status' => DeliveryStatus::class,
            'attempts' => 'integer',
            'queued_at' => 'datetime',
            'sent_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }
}

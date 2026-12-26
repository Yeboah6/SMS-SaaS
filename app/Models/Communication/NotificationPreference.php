<?php

namespace App\Models\Communication;

use App\Enums\Communication\CommunicationChannel;
use App\Enums\Communication\MessageCategory;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/** Phase 12. A member's choice for one category and channel in one school. No row means the default (on). */
class NotificationPreference extends Model
{
    use BelongsToSchool;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['category' => MessageCategory::class, 'channel' => CommunicationChannel::class, 'enabled' => 'boolean'];
    }
}

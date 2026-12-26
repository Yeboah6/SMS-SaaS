<?php

namespace App\Models\Communication;

use App\Enums\Communication\AnnouncementAudience;
use App\Enums\Communication\AnnouncementCategory;
use App\Enums\Communication\AnnouncementStatus;
use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 12. A school announcement. Its audience is kept as chosen (audiences plus optional class and stream targets);
 * the people it reached are fixed in announcement_recipients when it is published, and only they see it in the portals.
 */
class Announcement extends Model
{
    use BelongsToSchool, HasUlids;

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
            'status' => AnnouncementStatus::class,
            'category' => AnnouncementCategory::class,
            'audiences' => 'array',
            'is_important' => 'boolean',
            'send_email' => 'boolean',
            'publish_at' => 'datetime',
            'published_at' => 'datetime',
            'archived_at' => 'datetime',
            'recipient_count' => 'integer',
        ];
    }

    /**
     * @return array<int, AnnouncementAudience>
     */
    public function audienceList(): array
    {
        return array_values(array_filter(array_map(fn ($a) => AnnouncementAudience::tryFrom((string) $a), (array) $this->audiences)));
    }

    public function targets(): HasMany
    {
        return $this->hasMany(AnnouncementTarget::class);
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(AnnouncementRecipient::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function archiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archived_by');
    }
}

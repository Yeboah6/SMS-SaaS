<?php

namespace App\Models\Storage;

use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Phase 13. One physical file a school owns, for its storage usage. Written only by SchoolStorageUsage: when a file
 * is stored, and closed (deleted_at) when the file itself is removed from the disk. Hiding or archiving a record does
 * not close it, because the file still takes space.
 */
class StoredFile extends Model
{
    use BelongsToSchool;

    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['size_bytes' => 'integer', 'deleted_at' => 'datetime'];
    }

    public function scopeCurrent(Builder $query): Builder
    {
        return $query->whereNull('deleted_at');
    }

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}

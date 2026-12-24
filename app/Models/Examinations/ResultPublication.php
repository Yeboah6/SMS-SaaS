<?php

namespace App\Models\Examinations;

use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One release of an examination's results. Withdrawn publications (and their results) are kept as history. */
class ResultPublication extends Model
{
    use BelongsToSchool;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['incomplete' => 'boolean', 'published_at' => 'datetime', 'withdrawn_at' => 'datetime', 'version' => 'integer'];
    }

    public function examination(): BelongsTo
    {
        return $this->belongsTo(Examination::class);
    }

    public function results(): HasMany
    {
        return $this->hasMany(ExaminationResult::class);
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function withdrawer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'withdrawn_by');
    }

    public function isCurrent(): bool
    {
        return $this->withdrawn_at === null;
    }
}

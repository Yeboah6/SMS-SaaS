<?php

namespace App\Models\Academic;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Platform\School;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A school's own grading scale. A school may keep several; at most one is the default (database enforced). */
#[Fillable(['name', 'description', 'is_active'])]
class GradingSystem extends Model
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
        return ['is_default' => 'boolean', 'is_active' => 'boolean'];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function bands(): HasMany
    {
        return $this->hasMany(GradingBand::class)->orderBy('sort_order');
    }
}

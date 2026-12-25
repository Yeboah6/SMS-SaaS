<?php

namespace App\Models\Finance;

use App\Enums\Finance\ReductionType;
use App\Enums\People\RecordStatus;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A scholarship scheme; students receive awards of it (StudentScholarship) for an academic period. */
class Scholarship extends Model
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
        return ['coverage_type' => ReductionType::class, 'status' => RecordStatus::class, 'value' => 'decimal:2'];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(FeeCategory::class, 'fee_category_id');
    }

    public function awards(): HasMany
    {
        return $this->hasMany(StudentScholarship::class);
    }
}

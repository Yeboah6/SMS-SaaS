<?php

namespace App\Models\Academic;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One grade of a grading system: a score range (percent, inclusive) with its code, remark and pass/fail meaning. */
#[Fillable(['code', 'description', 'min_score', 'max_score', 'remark', 'grade_point', 'sort_order', 'is_pass'])]
class GradingBand extends Model
{
    use BelongsToSchool;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['min_score' => 'decimal:2', 'max_score' => 'decimal:2', 'grade_point' => 'decimal:2', 'sort_order' => 'integer', 'is_pass' => 'boolean'];
    }

    public function gradingSystem(): BelongsTo
    {
        return $this->belongsTo(GradingSystem::class);
    }
}

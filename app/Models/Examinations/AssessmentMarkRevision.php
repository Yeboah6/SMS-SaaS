<?php

namespace App\Models\Examinations;

use App\Enums\Academic\MarkStatus;
use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The previous value of a mark each time it changed, with who changed it and why. */
class AssessmentMarkRevision extends Model
{
    use BelongsToSchool;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['old_score' => 'decimal:2', 'new_score' => 'decimal:2', 'old_status' => MarkStatus::class, 'new_status' => MarkStatus::class];
    }

    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }

    public function mark(): BelongsTo
    {
        return $this->belongsTo(AssessmentMark::class, 'assessment_mark_id');
    }
}

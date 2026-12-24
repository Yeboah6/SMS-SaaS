<?php

namespace App\Models\Examinations;

use App\Enums\Academic\MarkStatus;
use App\Models\Concerns\BelongsToSchool;
use App\Models\People\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A student's mark for one component of one paper. Written only by MarksService. */
class AssessmentMark extends Model
{
    use BelongsToSchool;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['score' => 'decimal:2', 'status' => MarkStatus::class];
    }

    public function paper(): BelongsTo
    {
        return $this->belongsTo(ExaminationPaper::class, 'examination_paper_id');
    }

    public function component(): BelongsTo
    {
        return $this->belongsTo(AssessmentComponent::class, 'assessment_component_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class)->withTrashed();
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(AssessmentMarkRevision::class)->orderByDesc('id');
    }

    public function enteredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entered_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}

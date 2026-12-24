<?php

namespace App\Models\Examinations;

use App\Enums\Academic\ExaminationStatus;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\GradingSystem;
use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** An examination of a term: its components, papers (schedule), marks, publications and report cards. */
class Examination extends Model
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
        return ['status' => ExaminationStatus::class, 'starts_on' => 'date', 'ends_on' => 'date'];
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(ExaminationType::class, 'examination_type_id');
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function term(): BelongsTo
    {
        return $this->belongsTo(AcademicTerm::class, 'academic_term_id');
    }

    public function gradingSystem(): BelongsTo
    {
        return $this->belongsTo(GradingSystem::class);
    }

    public function components(): HasMany
    {
        return $this->hasMany(AssessmentComponent::class)->orderBy('sort_order');
    }

    public function papers(): HasMany
    {
        return $this->hasMany(ExaminationPaper::class);
    }

    public function publications(): HasMany
    {
        return $this->hasMany(ResultPublication::class)->orderByDesc('version');
    }

    /** The publication currently in force (none while draft, open or withdrawn). */
    public function currentPublication(): HasOne
    {
        return $this->hasOne(ResultPublication::class)->whereNull('withdrawn_at');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isDraft(): bool
    {
        return $this->status === ExaminationStatus::Draft;
    }

    public function isOpen(): bool
    {
        return $this->status === ExaminationStatus::Open;
    }

    public function isPublished(): bool
    {
        return $this->status === ExaminationStatus::Published;
    }
}

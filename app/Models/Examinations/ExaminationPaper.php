<?php

namespace App\Models\Examinations;

use App\Enums\Academic\PaperMarksStatus;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Academic\Subject;
use App\Models\Concerns\BelongsToSchool;
use App\Models\People\StaffMember;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An examination for one class (or stream) and subject: its date and time, and who enters its marks. */
class ExaminationPaper extends Model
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
        return ['paper_date' => 'date', 'marks_status' => PaperMarksStatus::class, 'submitted_at' => 'datetime'];
    }

    public function examination(): BelongsTo
    {
        return $this->belongsTo(Examination::class);
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function stream(): BelongsTo
    {
        return $this->belongsTo(ClassStream::class, 'class_stream_id');
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function marksTeacher(): BelongsTo
    {
        return $this->belongsTo(StaffMember::class, 'marks_teacher_id')->withTrashed();
    }

    public function marks(): HasMany
    {
        return $this->hasMany(AssessmentMark::class);
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function startTime(): ?string
    {
        return $this->starts_at ? substr((string) $this->starts_at, 0, 5) : null;
    }

    public function endTime(): ?string
    {
        return $this->ends_at ? substr((string) $this->ends_at, 0, 5) : null;
    }

    public function label(): string
    {
        return trim(($this->schoolClass?->name ?? '').' '.($this->stream?->name ?? '')).' · '.($this->subject?->name ?? '');
    }
}

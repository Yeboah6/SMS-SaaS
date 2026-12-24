<?php

namespace App\Models\Examinations;

use App\Enums\Academic\ReportCardStatus;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Concerns\BelongsToSchool;
use App\Models\People\Student;
use App\Models\People\StudentEnrolment;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A student's report card for an examination. Once published, its snapshot is what the card shows, whatever changes later. */
class ReportCard extends Model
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
            'status' => ReportCardStatus::class,
            'subject_remarks' => 'array',
            'snapshot' => 'array',
            'published_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    public function examination(): BelongsTo
    {
        return $this->belongsTo(Examination::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class)->withTrashed();
    }

    public function enrolment(): BelongsTo
    {
        return $this->belongsTo(StudentEnrolment::class, 'student_enrolment_id');
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function stream(): BelongsTo
    {
        return $this->belongsTo(ClassStream::class, 'class_stream_id');
    }

    public function term(): BelongsTo
    {
        return $this->belongsTo(AcademicTerm::class, 'academic_term_id');
    }

    public function publication(): BelongsTo
    {
        return $this->belongsTo(ResultPublication::class, 'result_publication_id');
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function isDraft(): bool
    {
        return $this->status === ReportCardStatus::Draft;
    }

    public function isPublished(): bool
    {
        return $this->status === ReportCardStatus::Published;
    }
}

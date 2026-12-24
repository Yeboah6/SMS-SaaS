<?php

namespace App\Models\Academic;

use App\Enums\Academic\PromotionDecision;
use App\Models\Concerns\BelongsToSchool;
use App\Models\People\Student;
use App\Models\People\StudentEnrolment;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A student's progression from one enrolment to the next (or to graduation). Never edited after it is written. */
class StudentPromotion extends Model
{
    use BelongsToSchool;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['decision' => PromotionDecision::class];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(PromotionBatch::class, 'promotion_batch_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class)->withTrashed();
    }

    public function fromEnrolment(): BelongsTo
    {
        return $this->belongsTo(StudentEnrolment::class, 'from_enrolment_id');
    }

    public function toEnrolment(): BelongsTo
    {
        return $this->belongsTo(StudentEnrolment::class, 'to_enrolment_id');
    }

    public function fromClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'from_school_class_id');
    }

    public function fromStream(): BelongsTo
    {
        return $this->belongsTo(ClassStream::class, 'from_class_stream_id');
    }

    public function toClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'to_school_class_id');
    }

    public function toStream(): BelongsTo
    {
        return $this->belongsTo(ClassStream::class, 'to_class_stream_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}

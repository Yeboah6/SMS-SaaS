<?php

namespace App\Models\Academic;

use App\Models\Concerns\BelongsToSchool;
use App\Models\People\StaffMember;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A teacher's class, optionally narrowed to one stream and one subject. Written only by TeachingAssignmentService.
 * Open assignments (no end date) are current; ended ones are kept as history.
 */
#[Fillable(['staff_member_id', 'school_class_id', 'class_stream_id', 'subject_id'])]
class TeachingAssignment extends Model
{
    use BelongsToSchool;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ended_on' => 'date'];
    }

    public function staffMember(): BelongsTo
    {
        return $this->belongsTo(StaffMember::class)->withTrashed();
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

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('ended_on');
    }

    public function isOpen(): bool
    {
        return $this->ended_on === null;
    }
}

<?php

namespace App\Models\Academic;

use App\Models\Concerns\BelongsToSchool;
use App\Models\People\StaffMember;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A teacher's class (and optionally subject). A foundation for allocation in a later phase; no workload is computed. */
#[Fillable(['staff_member_id', 'school_class_id', 'subject_id'])]
class TeachingAssignment extends Model
{
    use BelongsToSchool;

    public function staffMember(): BelongsTo
    {
        return $this->belongsTo(StaffMember::class);
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }
}

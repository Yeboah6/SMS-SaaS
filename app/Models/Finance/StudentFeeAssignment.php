<?php

namespace App\Models\Finance;

use App\Models\Concerns\BelongsToSchool;
use App\Models\People\Student;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A student who takes an optional fee. */
class StudentFeeAssignment extends Model
{
    use BelongsToSchool;

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class)->withTrashed();
    }

    public function structure(): BelongsTo
    {
        return $this->belongsTo(FeeStructure::class, 'fee_structure_id');
    }
}

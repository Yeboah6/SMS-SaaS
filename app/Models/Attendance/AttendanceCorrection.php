<?php

namespace App\Models\Attendance;

use App\Enums\Academic\AttendanceStatus;
use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A change to a recorded attendance mark: the old and new status, the reason and who made it. */
class AttendanceCorrection extends Model
{
    use BelongsToSchool;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['old_status' => AttendanceStatus::class, 'new_status' => AttendanceStatus::class];
    }

    public function corrector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'corrected_by');
    }

    /** The student mark that was corrected (null for a staff entry). */
    public function record(): BelongsTo
    {
        return $this->belongsTo(StudentAttendance::class, 'student_attendance_id');
    }

    /** The staff entry that was corrected (null for a student mark). */
    public function staffEntry(): BelongsTo
    {
        return $this->belongsTo(StaffAttendance::class, 'staff_attendance_id');
    }
}

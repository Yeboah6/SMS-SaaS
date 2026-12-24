<?php

namespace App\Models\Attendance;

use App\Enums\Academic\AttendanceStatus;
use App\Models\Concerns\BelongsToSchool;
use App\Models\People\StaffMember;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A staff member's attendance on one day. Separate from employment status, which says whether they are employed at all. */
class StaffAttendance extends Model
{
    use BelongsToSchool;

    protected $table = 'staff_attendance';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['status' => AttendanceStatus::class, 'attendance_date' => 'date'];
    }

    public function staffMember(): BelongsTo
    {
        return $this->belongsTo(StaffMember::class)->withTrashed();
    }

    public function corrections(): HasMany
    {
        return $this->hasMany(AttendanceCorrection::class)->orderByDesc('id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}

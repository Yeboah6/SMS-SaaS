<?php

namespace App\Services\Students;

use App\Contracts\Subscriptions\ActiveEnrolmentCounter;
use App\Enums\People\EnrolmentStatus;
use App\Enums\People\StudentStatus;
use App\Models\Platform\School;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The active student count used by the Phase 6 capacity service. A student counts when:
 *  - they have an enrolment with status `active` (a student can have at most one; database enforced),
 *  - their record status is `active` or `suspended` (a suspended student keeps their place), and
 *  - their record is not deleted.
 * Applicants, and students who were transferred, withdrew, graduated or became inactive (their enrolment is ended),
 * do not count. Historical enrolments are never deleted to free places.
 */
class ActiveStudentCounter implements ActiveEnrolmentCounter
{
    public function isAvailable(): bool
    {
        return true;
    }

    public function activeCount(School $school): int
    {
        return $this->active()
            ->where('student_enrolments.school_id', $school->getKey())
            ->where('students.school_id', $school->getKey())
            ->count();
    }

    /**
     * Phase 14 (platform analytics): the same count for every school at once, keyed by school id. One query; the
     * platform sees the numbers only, never the students.
     *
     * @return array<int, int>
     */
    public function activeCountsBySchool(): array
    {
        return $this->active()
            ->whereColumn('students.school_id', 'student_enrolments.school_id')
            ->groupBy('student_enrolments.school_id')
            ->selectRaw('student_enrolments.school_id as school_id, COUNT(*) as total')
            ->pluck('total', 'school_id')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    private function active(): Builder
    {
        return DB::table('student_enrolments')
            ->join('students', 'students.id', '=', 'student_enrolments.student_id')
            ->where('student_enrolments.status', EnrolmentStatus::Active->value)
            ->whereIn('students.status', [StudentStatus::Active->value, StudentStatus::Suspended->value])
            ->whereNull('students.deleted_at');
    }
}

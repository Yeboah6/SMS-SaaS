<?php

namespace App\Contracts\Subscriptions;

use App\Models\Platform\School;

/**
 * Counts a school's ACTIVE students for capacity checks: students holding an active enrolment (at most one each),
 * excluding applicants, historical, graduated, transferred, withdrawn, inactive and deleted records. Implemented by
 * App\Services\Students\ActiveStudentCounter (Phase 9).
 */
interface ActiveEnrolmentCounter
{
    /** False when no enrolment module provides a count (the capacity screens then say so instead of showing zero). */
    public function isAvailable(): bool;

    public function activeCount(School $school): int;
}

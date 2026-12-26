<?php

namespace App\Services\Academic;

use App\Enums\Permission;
use App\Models\People\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Phase 12. Which students a user with students.view may open. Portal members (portal.access: the Teacher, Class
 * Teacher and Subject Teacher roles, or a school's own role that includes it) who hold neither school.dashboard.view
 * nor academics.all_classes see only students currently enrolled in a class or stream they teach (TeacherScope), and
 * nothing without a teaching staff record: never the whole school. Everyone else with students.view (administrators,
 * admissions and finance staff, and office roles a school creates without portal access) sees every student, as
 * before. Applies to the student list and its export, the student pages and everything under them; a direct URL is
 * checked the same way as the list.
 */
class StudentReach
{
    public function schoolWide(User $user): bool
    {
        return $user->hasPermissionTo(Permission::AcademicsAllClasses->value)
            || $user->hasPermissionTo(Permission::SchoolDashboardView->value)
            || ! $user->hasPermissionTo(Permission::PortalAccess->value);
    }

    /** Narrows a students query to the ones the user may open. */
    public function restrict(User $user, Builder $students): Builder
    {
        if ($this->schoolWide($user)) {
            return $students;
        }

        $scope = TeacherScope::for($user);

        return $students->whereHas('currentEnrolment', fn (Builder $q) => $scope->restrictStreams($q));
    }

    public function reaches(User $user, Student $student): bool
    {
        if ($this->schoolWide($user)) {
            return true;
        }

        $enrolment = $student->currentEnrolment()->first(['id', 'school_class_id', 'class_stream_id']);

        return $enrolment !== null
            && TeacherScope::for($user)->covers((int) $enrolment->school_class_id, $enrolment->class_stream_id ? (int) $enrolment->class_stream_id : null, null, true);
    }
}

<?php

namespace App\Services\Portal;

use App\Enums\People\EmploymentStatus;
use App\Enums\People\StaffCategory;
use App\Enums\Permission;
use App\Models\People\Guardian;
use App\Models\People\StaffMember;
use App\Models\People\Student;
use App\Models\User;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Phase 12. What a member is in the portal of the current school, from the school's own records:
 *
 * - a teacher: their account is linked to an active teacher's staff record (what they teach comes from TeacherScope);
 * - a parent: their account is linked to a guardian record (through an accepted portal invitation), and the children
 *   are the students linked to that guardian;
 * - a student: their account is linked to their own student record.
 *
 * Every lookup is scoped to the current school, so the same account sees different (or no) children in another
 * school. A child or record that is not the member's own is "not found" (404), never shown.
 */
class PortalAccess
{
    public function __construct(private readonly SchoolContext $context) {}

    public function guardian(User $user): ?Guardian
    {
        return Guardian::query()->where('user_id', $user->getKey())->first();
    }

    /**
     * The guardian's children in this school (any status; former students stay visible to their guardians).
     *
     * @return Collection<int, Student>
     */
    public function children(User $user): Collection
    {
        $guardian = $this->guardian($user);

        if ($guardian === null) {
            return new Collection;
        }

        return Student::query()
            ->whereIn('id', DB::table('guardian_student')->where('guardian_id', $guardian->getKey())->select('student_id'))
            ->with(['currentEnrolment.schoolClass:id,name', 'currentEnrolment.stream:id,name'])
            ->orderBy('first_name')->orderBy('last_name')->get();
    }

    /** One of the guardian's children, or 404. */
    public function child(User $user, string $publicId): Student
    {
        $guardian = $this->guardian($user);

        $student = $guardian === null ? null : Student::query()->where('public_id', $publicId)
            ->whereIn('id', DB::table('guardian_student')->where('guardian_id', $guardian->getKey())->select('student_id'))
            ->first();

        return $student ?? throw new NotFoundHttpException;
    }

    public function student(User $user): ?Student
    {
        return Student::query()->where('user_id', $user->getKey())->first();
    }

    public function staff(User $user): ?StaffMember
    {
        return StaffMember::query()->where('user_id', $user->getKey())->first();
    }

    public function isTeacher(User $user): bool
    {
        $staff = $this->staff($user);

        return $staff !== null && $staff->category === StaffCategory::Teaching && $staff->employment_status === EmploymentStatus::Active;
    }

    /**
     * @return array{teacher: bool, parent: bool, student: bool, children: array<int, array{id: string, name: string}>}
     */
    public function personas(User $user): array
    {
        $children = $this->children($user);

        return [
            'teacher' => $this->isTeacher($user),
            'parent' => $this->guardian($user) !== null,
            'student' => $this->student($user) !== null,
            'children' => $children->map(fn (Student $s) => ['id' => $s->public_id, 'name' => $s->preferred_name ?: $s->first_name])->values()->all(),
        ];
    }

    /** Members without the school dashboard (teachers, parents, students) work in the portal. */
    public function usesPortal(User $user): bool
    {
        return ! $user->checkPermissionTo(Permission::SchoolDashboardView->value) && $user->checkPermissionTo(Permission::PortalAccess->value);
    }

    /**
     * Where the member starts after signing in: the finance workspace for finance staff, the school dashboard for
     * other staff with it, the portal for everyone else with portal access.
     */
    public function home(User $user): string
    {
        if ($user->checkPermissionTo(Permission::SchoolDashboardView->value)) {
            return $this->financeFocused($user) ? '/school/finance' : '/school';
        }

        return $user->checkPermissionTo(Permission::PortalAccess->value) ? '/portal' : '/school';
    }

    /** Finance staff (Accountant, Bursar and similar roles): finance without school leadership or academic work. */
    public function financeFocused(User $user): bool
    {
        if (! $user->checkPermissionTo(Permission::FinanceView->value)) {
            return false;
        }

        foreach ([Permission::SchoolSettingsManage, Permission::UsersManage, Permission::AcademicsAllClasses, Permission::ExaminationsView, Permission::AttendanceRecord] as $other) {
            if ($user->checkPermissionTo($other->value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Of the given accounts, those holding the school dashboard permission in the current school (through a role or
     * directly), in one query; used to send staff to the school area and everyone else to the portal.
     *
     * @param  array<int, int>  $userIds
     * @return array<int, int>
     */
    public function dashboardUserIds(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $team = config('permission.column_names.team_foreign_key');
        $schoolId = $this->context->idOrFail();
        $morph = (new User)->getMorphClass();
        $permission = Permission::SchoolDashboardView->value;

        $viaRoles = DB::table('model_has_roles')
            ->join('role_has_permissions', 'role_has_permissions.role_id', '=', 'model_has_roles.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->where('model_has_roles.'.$team, $schoolId)->where('model_has_roles.model_type', $morph)
            ->where('permissions.name', $permission)->whereIn('model_has_roles.model_id', $userIds)
            ->pluck('model_has_roles.model_id');

        $direct = DB::table('model_has_permissions')
            ->join('permissions', 'permissions.id', '=', 'model_has_permissions.permission_id')
            ->where('model_has_permissions.'.$team, $schoolId)->where('model_has_permissions.model_type', $morph)
            ->where('permissions.name', $permission)->whereIn('model_has_permissions.model_id', $userIds)
            ->pluck('model_has_permissions.model_id');

        return $viaRoles->merge($direct)->map(fn ($id) => (int) $id)->unique()->values()->all();
    }
}

<?php

namespace App\Services\Authorization;

use App\Enums\Permission;
use App\Enums\SchoolRole;
use App\Models\User;
use App\Services\Tenancy\SchoolContext;
use Spatie\Permission\Models\Role;

/**
 * Which school roles a member may give out, and whose access they may change. Invitations, role assignment and
 * removal, suspension, reinstatement and revocation all ask this class.
 *
 * The rule since Phase 4 is that an actor may give out a role only when they hold every permission in it, so nobody
 * can make a member more powerful than themselves. Phase 10 showed that the rule ties staff administration to academic
 * work: to invite or manage a teacher, an administrator had to hold the teacher's marks-entry and report-card-remark
 * permissions too.
 *
 * So there is one written-out exception, and nothing else is relaxed:
 *
 * - The actor must hold roles.assign_teaching.
 * - The role must be one of this school's system teaching roles: Teacher, Class Teacher or Subject Teacher. Custom
 *   roles never qualify, and custom roles cannot take those names.
 * - Only marks.enter and report_cards.remark may be missing from the actor. Every other permission in the role must
 *   still be held, so a teaching role that carried anything more (results.publish, for example) could not be given out
 *   this way.
 *
 * The actor never gets the permissions themselves. Whoever is given the role works within the teacher's scope:
 * marks and remarks only for the classes and subjects they are assigned to.
 */
class RoleAssignmentPolicy
{
    public function __construct(private readonly SchoolContext $context) {}

    /** @return array<int, SchoolRole> the system roles roles.assign_teaching gives out */
    public static function teachingRoles(): array
    {
        return [SchoolRole::Teacher, SchoolRole::ClassTeacher, SchoolRole::SubjectTeacher];
    }

    /** @return array<int, Permission> the academic permissions it may give out without holding them */
    public static function delegatedPermissions(): array
    {
        return [Permission::MarksEnter, Permission::ReportCardsRemark];
    }

    /** The role belongs to the school of the current context (never another school's, never a platform role). */
    public function isSchoolRole(Role $role): bool
    {
        return $this->context->hasSchool()
            && (int) $role->getAttribute(config('permission.column_names.team_foreign_key')) === $this->context->id()
            && $role->guard_name === config('access.guard');
    }

    /**
     * The role's permissions that the actor neither holds nor may delegate. Empty when the actor may give out the role.
     *
     * @return array<int, string>
     */
    public function missing(User $actor, Role $role): array
    {
        $role->loadMissing('permissions');
        $delegable = $this->delegable($actor, $role);

        return $role->permissions->pluck('name')
            ->reject(fn (string $name): bool => Permission::isBaseline($name) || in_array($name, $delegable, true) || $actor->hasPermissionTo($name))
            ->values()->all();
    }

    public function canAssign(User $actor, Role $role): bool
    {
        return $this->isSchoolRole($role) && $this->missing($actor, $role) === [];
    }

    /**
     * The actor may change the member's access in the current school (suspend, reinstate, revoke, add or remove a
     * role) only if they could have given out every role the member holds here, and hold any permission given to the
     * member directly.
     */
    public function canManage(User $actor, User $member): bool
    {
        if (! $this->context->hasSchool()) {
            return false;
        }

        // Read fresh for the current school: Spatie filters both relations by the current team.
        foreach ($member->roles()->with('permissions')->get() as $role) {
            if (! $this->canAssign($actor, $role)) {
                return false;
            }
        }

        return $member->permissions()->get()->pluck('name')
            ->every(fn (string $name): bool => Permission::isBaseline($name) || $actor->hasPermissionTo($name));
    }

    /** @return array<int, string> */
    private function delegable(User $actor, Role $role): array
    {
        $teaching = array_map(fn (SchoolRole $r): string => $r->value, self::teachingRoles());

        // checkPermissionTo: false (not an exception) where the permission has not been synchronised yet.
        if (! $this->isSchoolRole($role) || ! in_array($role->name, $teaching, true)
            || ! $actor->checkPermissionTo(Permission::RolesAssignTeaching->value)) {
            return [];
        }

        return array_map(fn (Permission $p): string => $p->value, self::delegatedPermissions());
    }
}

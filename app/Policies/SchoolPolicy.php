<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Platform\School;
use App\Models\User;

/** Platform-side authorization for schools. School permissions are never consulted here. */
class SchoolPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo(Permission::PlatformSchoolsView->value);
    }

    public function view(User $user, School $school): bool
    {
        return $user->hasPermissionTo(Permission::PlatformSchoolsView->value);
    }

    /** Private school information: members, settings and academic configuration. */
    public function viewDetails(User $user, School $school): bool
    {
        return $user->hasPermissionTo(Permission::PlatformSchoolsViewDetails->value);
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo(Permission::PlatformSchoolsManage->value);
    }

    /** Platform help with a school's set-up: (re)inviting its administrator and sending reminders. */
    public function assistOnboarding(User $user, School $school): bool
    {
        return $user->hasPermissionTo(Permission::PlatformSchoolsManage->value);
    }

    public function activate(User $user, School $school): bool
    {
        return $user->hasPermissionTo(Permission::PlatformSchoolsManage->value);
    }

    public function update(User $user, School $school): bool
    {
        return $user->hasPermissionTo(Permission::PlatformSchoolsUpdate->value);
    }

    public function suspend(User $user, School $school): bool
    {
        return $user->hasPermissionTo(Permission::PlatformSchoolsSuspend->value);
    }

    public function reactivate(User $user, School $school): bool
    {
        return $user->hasPermissionTo(Permission::PlatformSchoolsReactivate->value);
    }
}

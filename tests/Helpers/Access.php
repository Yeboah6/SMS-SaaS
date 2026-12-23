<?php

use App\Enums\MembershipStatus;
use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Models\Access\SchoolMembership;
use App\Models\Platform\School;
use App\Models\User;
use App\Services\Authorization\PermissionSynchroniser;
use App\Services\Tenancy\SchoolContext;
use Spatie\Permission\Models\Role;

function seedAccessControl(): void
{
    app(SchoolContext::class)->runAsPlatform(function (): void {
        $synchroniser = app(PermissionSynchroniser::class);
        $synchroniser->platformRoles();
        $synchroniser->allSchools();
    });
}

function schoolRoleModel(School $school, SchoolRole|string $role): Role
{
    return Role::query()
        ->where('name', $role instanceof SchoolRole ? $role->value : $role)
        ->where('guard_name', 'web')
        ->where('school_id', $school->getKey())
        ->firstOrFail();
}

function joinSchool(User $user, School $school, SchoolRole|string $role = SchoolRole::Teacher, MembershipStatus $status = MembershipStatus::Active): SchoolMembership
{
    return app(SchoolContext::class)->runAs($school, function () use ($user, $school, $role, $status): SchoolMembership {
        $membership = (new SchoolMembership)->forceFill([
            'user_id' => $user->getKey(),
            'status' => $status,
            'invited_at' => now(),
            'joined_at' => $status === MembershipStatus::Active ? now() : null,
        ]);
        $membership->save();

        $user->assignRole(schoolRoleModel($school, $role));

        return $membership;
    });
}

function makePlatformUser(PlatformRole $role = PlatformRole::SuperAdmin, ?User $user = null): User
{
    $user ??= User::factory()->create();

    app(SchoolContext::class)->runAsPlatform(function () use ($user, $role): void {
        app(PermissionSynchroniser::class)->platformRoles();

        $user->assignRole(
            Role::query()->where('name', $role->value)->where('guard_name', 'web')->where('school_id', config('access.platform_team_id'))->firstOrFail(),
        );
    });

    return $user;
}

/** Runs the callback as the given school, so permission checks use that school's team. */
function inSchool(School $school, Closure $callback): mixed
{
    return app(SchoolContext::class)->runAs($school, $callback);
}

function inPlatform(Closure $callback): mixed
{
    return app(SchoolContext::class)->runAsPlatform($callback);
}

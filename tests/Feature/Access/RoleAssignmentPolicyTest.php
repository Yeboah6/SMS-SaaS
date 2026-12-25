<?php

use App\Enums\MembershipStatus;
use App\Enums\Permission;
use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Models\Access\SchoolInvitation;
use App\Models\Access\SchoolMembership;
use App\Models\Audit\SchoolAuditLog;
use App\Models\User;
use App\Services\Authorization\InvitationService;
use App\Services\Authorization\RoleAssignmentPolicy;
use App\Services\Authorization\RoleManagementService;
use Illuminate\Auth\Access\AuthorizationException;
use Spatie\Permission\Models\Role;

/*
| Phase 10.1: staff administration is kept apart from academic work. A School Administrator invites and manages
| teachers through roles.assign_teaching without holding marks.enter or report_cards.remark, and gets no other way to
| hand out a permission they lack.
*/

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->school = $this->fixture['bright'];
    $this->bright = 'http://brightfuture.platform.test';
    $this->royal = 'http://royalacademy.platform.test';
    $this->admin = User::factory()->create();
    joinSchool($this->admin, $this->school, SchoolRole::SchoolAdministrator);
    $this->teacherRole = schoolRoleModel($this->school, SchoolRole::Teacher);
    Notification::fake();
});

/** @return array<int, string> */
function rolePermissionNames(SchoolRole $role): array
{
    return array_map(fn (Permission $p) => $p->value, $role->permissions());
}

it('separates staff administration from academic work in the default roles', function () {
    expect(rolePermissionNames(SchoolRole::SchoolAdministrator))
        ->toContain('users.manage', 'roles.manage', 'roles.assign_teaching', 'teaching_assignments.manage', 'teachers.update', 'staff.update')
        ->not->toContain('marks.enter')->not->toContain('report_cards.remark')->not->toContain('marks.correct')
        ->not->toContain('results.publish')->not->toContain('examinations.manage');

    foreach (RoleAssignmentPolicy::teachingRoles() as $role) {
        expect(rolePermissionNames($role))
            ->toContain('marks.enter', 'report_cards.remark', 'examinations.view', 'results.view')
            ->not->toContain('marks.correct')->not->toContain('results.publish')->not->toContain('examinations.manage')
            ->not->toContain('academics.all_classes')->not->toContain('roles.assign_teaching')->not->toContain('users.manage');
    }

    // The role rows each school was given match.
    inSchool($this->school, function () {
        expect($this->admin->hasPermissionTo('marks.enter'))->toBeFalse()
            ->and($this->admin->hasPermissionTo('report_cards.remark'))->toBeFalse()
            ->and($this->admin->hasPermissionTo('roles.assign_teaching'))->toBeTrue()
            ->and($this->teacherRole->permissions->pluck('name')->all())->toContain('marks.enter', 'report_cards.remark');
    });
});

it('lets a school administrator invite to every teaching role without receiving marks.enter or report_cards.remark', function () {
    foreach (RoleAssignmentPolicy::teachingRoles() as $i => $role) {
        $this->actingAs($this->admin)->post("{$this->bright}/school/invitations", ['email' => "teacher{$i}@example.test", 'role_id' => schoolRoleModel($this->school, $role)->id])
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    inSchool($this->school, function () {
        $admin = User::query()->findOrFail($this->admin->id);

        expect(SchoolInvitation::query()->with('intendedRole')->get()->pluck('intendedRole.name')->sort()->values()->all())
            ->toBe([SchoolRole::ClassTeacher->value, SchoolRole::SubjectTeacher->value, SchoolRole::Teacher->value])
            ->and($admin->getRoleNames()->all())->toBe([SchoolRole::SchoolAdministrator->value])
            ->and($admin->hasPermissionTo('marks.enter'))->toBeFalse()
            ->and($admin->hasPermissionTo('report_cards.remark'))->toBeFalse();
    });
});

it('lets the invited teacher keep the teaching permissions', function () {
    [, $token] = inSchool($this->school, fn () => app(InvitationService::class)->create($this->admin, 'ama.teacher@example.test', $this->teacherRole, $this->bright));
    $teacher = inSchool($this->school, fn () => app(InvitationService::class)->accept($token, null, ['name' => 'Ama Teacher', 'password' => 'a-long-test-password']));

    inSchool($this->school, fn () => expect($teacher->getRoleNames()->all())->toBe([SchoolRole::Teacher->value])
        ->and(collect(rolePermissionNames(SchoolRole::Teacher))->every(fn (string $name) => $teacher->hasPermissionTo($name)))->toBeTrue()
        ->and($teacher->hasPermissionTo('marks.correct'))->toBeFalse()
        ->and($teacher->hasPermissionTo('roles.assign_teaching'))->toBeFalse());
});

it('lets a school administrator assign and remove the teaching roles, and records both', function () {
    $member = User::factory()->create();
    $membership = joinSchool($member, $this->school, SchoolRole::NonTeachingStaff);
    $url = "{$this->bright}/school/members/{$membership->public_id}/roles";

    $this->actingAs($this->admin)->post($url, ['role_id' => $this->teacherRole->id])->assertRedirect()->assertSessionHasNoErrors();
    inSchool($this->school, fn () => expect($member->fresh()->getRoleNames()->sort()->values()->all())->toBe([SchoolRole::NonTeachingStaff->value, SchoolRole::Teacher->value])
        ->and($member->fresh()->hasPermissionTo('marks.enter'))->toBeTrue());

    $this->delete("{$url}/{$this->teacherRole->id}")->assertRedirect()->assertSessionHasNoErrors();
    inSchool($this->school, fn () => expect($member->fresh()->getRoleNames()->all())->toBe([SchoolRole::NonTeachingStaff->value])
        ->and($member->fresh()->hasPermissionTo('marks.enter'))->toBeFalse()
        ->and(SchoolAuditLog::query()->whereIn('action', ['role.assigned', 'role.removed'])->where('user_id', $this->admin->id)->orderBy('id')->pluck('action')->all())
        ->toBe(['role.assigned', 'role.removed']));
});

it('gives a school administrator no way to take the academic permissions for themselves', function () {
    $own = inSchool($this->school, fn () => $this->admin->memberships()->first());
    $owner = User::factory()->create();
    joinSchool($owner, $this->school, SchoolRole::Proprietor);
    $clerk = inSchool($this->school, fn () => app(RoleManagementService::class)->create($owner, 'Marks clerk', ['marks.enter', 'report_cards.remark']));
    $member = User::factory()->create();
    $membership = joinSchool($member, $this->school, SchoolRole::NonTeachingStaff);
    $this->actingAs($this->admin);

    // Not by giving themselves a teaching role.
    $this->post("{$this->bright}/school/members/{$own->public_id}/roles", ['role_id' => $this->teacherRole->id])->assertForbidden();

    // Not by creating a role that carries the permissions.
    $this->post("{$this->bright}/school/roles", ['name' => 'Marks entry', 'permissions' => ['marks.enter']])->assertForbidden();
    $this->post("{$this->bright}/school/roles", ['name' => 'Remarks', 'permissions' => ['report_cards.remark']])->assertForbidden();

    // Not by changing a system role.
    $this->put("{$this->bright}/school/roles/".schoolRoleModel($this->school, SchoolRole::SchoolAdministrator)->id, ['name' => 'School Administrator', 'permissions' => ['marks.enter']])->assertForbidden();

    // Not by giving out a custom role that carries them: the exception covers the system teaching roles only.
    $this->post("{$this->bright}/school/invitations", ['email' => 'clerk@example.test', 'role_id' => $clerk->id])->assertForbidden();
    $this->post("{$this->bright}/school/members/{$membership->public_id}/roles", ['role_id' => $clerk->id])->assertForbidden();

    inSchool($this->school, function () use ($member) {
        $admin = User::query()->findOrFail($this->admin->id);

        expect($admin->getRoleNames()->all())->toBe([SchoolRole::SchoolAdministrator->value])
            ->and($admin->hasPermissionTo('marks.enter'))->toBeFalse()
            ->and($admin->hasPermissionTo('report_cards.remark'))->toBeFalse()
            ->and($member->fresh()->getRoleNames()->all())->toBe([SchoolRole::NonTeachingStaff->value])
            ->and(SchoolInvitation::query()->count())->toBe(0)
            ->and(Role::query()->where('name', 'Marks entry')->exists())->toBeFalse();
    });
});

it('refuses leadership, examination, finance and platform roles to a school administrator', function () {
    $member = User::factory()->create();
    $membership = joinSchool($member, $this->school, SchoolRole::Teacher);
    $this->actingAs($this->admin);

    foreach ([SchoolRole::Proprietor, SchoolRole::Headteacher, SchoolRole::AssistantHeadteacher, SchoolRole::ExaminationOfficer, SchoolRole::Accountant] as $i => $role) {
        $id = schoolRoleModel($this->school, $role)->id;
        $this->post("{$this->bright}/school/invitations", ['email' => "leader{$i}@example.test", 'role_id' => $id])->assertForbidden();
        $this->post("{$this->bright}/school/members/{$membership->public_id}/roles", ['role_id' => $id])->assertForbidden();
    }

    // A platform role is not one of this school's roles: not found by its id, and refused by the services.
    $platform = inPlatform(fn () => Role::query()->where('name', PlatformRole::SuperAdmin->value)->where('school_id', config('access.platform_team_id'))->firstOrFail());
    $this->post("{$this->bright}/school/invitations", ['email' => 'platform@example.test', 'role_id' => $platform->id])->assertNotFound();
    $this->post("{$this->bright}/school/members/{$membership->public_id}/roles", ['role_id' => $platform->id])->assertNotFound();

    inSchool($this->school, function () use ($platform, $member) {
        expect(fn () => app(InvitationService::class)->create($this->admin, 'platform@example.test', $platform, $this->bright))
            ->toThrow(AuthorizationException::class, 'That role does not belong to this school.')
            ->and(fn () => app(RoleManagementService::class)->assign($this->admin, $member, $platform))->toThrow(AuthorizationException::class)
            ->and(app(RoleAssignmentPolicy::class)->canAssign($this->admin, $platform))->toBeFalse()
            ->and(SchoolInvitation::query()->count())->toBe(0)
            ->and($member->fresh()->getRoleNames()->all())->toBe([SchoolRole::Teacher->value]);
    });
});

it('offers a school administrator only the roles they may give out', function () {
    $roles = collect($this->actingAs($this->admin)->get("{$this->bright}/school/access")->assertOk()->viewData('page')['props']['roles'])
        ->mapWithKeys(fn (array $role) => [$role['name'] => $role['assignable']]);

    // Phase 11 gave the Inventory Officer the inventory permissions, which the administrator does not hold, so like the
    // Accountant and Bursar it is now given out by the proprietor or headteacher (the administrator is not given
    // inventory rights just to keep assigning it).
    expect($roles->filter()->keys()->sort()->values()->all())->toBe(collect([
        SchoolRole::SchoolAdministrator, SchoolRole::Teacher, SchoolRole::ClassTeacher, SchoolRole::SubjectTeacher,
        SchoolRole::AdmissionsOfficer, SchoolRole::NonTeachingStaff, SchoolRole::Parent, SchoolRole::Student,
    ])->map->value->sort()->values()->all())
        ->and($roles[SchoolRole::InventoryOfficer->value])->toBeFalse()
        ->and($roles[SchoolRole::Accountant->value])->toBeFalse();
});

it('keeps role assignment inside the school', function () {
    $royal = $this->fixture['royal'];
    $royalTeacher = schoolRoleModel($royal, SchoolRole::Teacher);
    $member = User::factory()->create();
    $membership = joinSchool($member, $this->school, SchoolRole::NonTeachingStaff);
    joinSchool($member, $royal, SchoolRole::NonTeachingStaff);
    $this->actingAs($this->admin);

    // Royal Academy's teaching role is not found in Bright Future, and the services refuse it.
    $this->post("{$this->bright}/school/invitations", ['email' => 'royal.teacher@example.test', 'role_id' => $royalTeacher->id])->assertNotFound();
    $this->post("{$this->bright}/school/members/{$membership->public_id}/roles", ['role_id' => $royalTeacher->id])->assertNotFound();
    inSchool($this->school, fn () => expect(fn () => app(InvitationService::class)->create($this->admin, 'royal.teacher@example.test', $royalTeacher, $this->bright))
        ->toThrow(AuthorizationException::class, 'That role does not belong to this school.')
        ->and(app(RoleAssignmentPolicy::class)->canAssign($this->admin, $royalTeacher))->toBeFalse());

    // Bright Future's administrator has no access to Royal Academy at all.
    $this->post("{$this->royal}/school/invitations", ['email' => 'royal.teacher@example.test', 'role_id' => $royalTeacher->id])->assertForbidden();

    // A teaching role given in Bright Future exists only there.
    $this->post("{$this->bright}/school/members/{$membership->public_id}/roles", ['role_id' => $this->teacherRole->id])->assertRedirect()->assertSessionHasNoErrors();
    expect(inSchool($this->school, fn () => $member->fresh()->hasPermissionTo('marks.enter')))->toBeTrue()
        ->and(inSchool($royal, fn () => [$member->fresh()->getRoleNames()->all(), $member->fresh()->hasPermissionTo('marks.enter')]))
        ->toBe([[SchoolRole::NonTeachingStaff->value], false]);
});

it('does not carry teaching permissions, or the right to give them out, from one school into another', function () {
    $royal = $this->fixture['royal'];
    // Abena teaches in Bright Future and administers Royal Academy. The same User object is used throughout.
    $abena = User::factory()->create();
    joinSchool($abena, $this->school, SchoolRole::Teacher);
    joinSchool($abena, $royal, SchoolRole::SchoolAdministrator);
    $owner = User::factory()->create();
    joinSchool($owner, $royal, SchoolRole::Proprietor);
    $royalClerk = inSchool($royal, fn () => app(RoleManagementService::class)->create($owner, 'Marks clerk', ['marks.enter']));

    foreach ([1, 2] as $round) {
        inSchool($this->school, fn () => expect([$abena->hasPermissionTo('marks.enter'), $abena->hasPermissionTo('roles.assign_teaching'), $abena->hasPermissionTo('users.manage')])
            ->toBe([true, false, false]));

        inSchool($royal, function () use ($abena, $royal, $royalClerk) {
            $policy = app(RoleAssignmentPolicy::class);

            // Her marks.enter in Bright Future does not count here: the custom role carrying it is refused.
            expect([$abena->hasPermissionTo('marks.enter'), $abena->hasPermissionTo('roles.assign_teaching')])->toBe([false, true])
                ->and($policy->canAssign($abena, $royalClerk))->toBeFalse()
                ->and($policy->canAssign($abena, schoolRoleModel($royal, SchoolRole::Teacher)))->toBeTrue();
        });
    }

    // Over HTTP: she invites a teacher in Royal Academy, but not to the custom role, and invites nobody in Bright Future.
    $this->actingAs($abena)->post("{$this->royal}/school/invitations", ['email' => 'kofi.teacher@example.test', 'role_id' => schoolRoleModel($royal, SchoolRole::Teacher)->id])
        ->assertRedirect()->assertSessionHasNoErrors();
    $this->post("{$this->royal}/school/invitations", ['email' => 'clerk@example.test', 'role_id' => $royalClerk->id])->assertForbidden();
    $this->post("{$this->bright}/school/invitations", ['email' => 'esi.teacher@example.test', 'role_id' => $this->teacherRole->id])->assertForbidden();

    expect(inSchool($royal, fn () => SchoolInvitation::query()->pluck('email')->all()))->toBe(['kofi.teacher@example.test'])
        ->and(inSchool($this->school, fn () => SchoolInvitation::query()->count()))->toBe(0);
});

it('lets a school administrator suspend, reinstate and revoke every kind of teacher', function () {
    foreach (RoleAssignmentPolicy::teachingRoles() as $role) {
        $member = User::factory()->create();
        $membership = joinSchool($member, $this->school, $role);
        $url = "{$this->bright}/school/members/{$membership->public_id}";

        $this->actingAs($this->admin)->post("{$url}/suspend", ['reason' => 'Under review'])->assertRedirect()->assertSessionHasNoErrors();
        expect(inPlatform(fn () => SchoolMembership::query()->findOrFail($membership->id)->status))->toBe(MembershipStatus::Suspended);
        $this->post("{$url}/reinstate")->assertRedirect()->assertSessionHasNoErrors();
        expect(inPlatform(fn () => SchoolMembership::query()->findOrFail($membership->id)->status))->toBe(MembershipStatus::Active);
        $this->post("{$url}/revoke", ['reason' => 'Left the school'])->assertRedirect()->assertSessionHasNoErrors();
        expect(inPlatform(fn () => SchoolMembership::query()->findOrFail($membership->id)->status))->toBe(MembershipStatus::Revoked)
            ->and(inSchool($this->school, fn () => $member->fresh()->getRoleNames()->all()))->toBe([]);
    }

    expect(inSchool($this->school, fn () => SchoolAuditLog::query()->where('user_id', $this->admin->id)
        ->whereIn('action', ['membership.suspended', 'membership.reinstated', 'membership.revoked'])->count()))->toBe(9);
});

it('stops a school administrator reinstating, or changing the roles of, someone with more permissions', function () {
    $owner = User::factory()->create();
    $ownerMembership = joinSchool($owner, $this->school, SchoolRole::Proprietor, MembershipStatus::Suspended);
    $head = User::factory()->create();
    $headMembership = joinSchool($head, $this->school, SchoolRole::Headteacher);
    inSchool($this->school, fn () => $head->assignRole($this->teacherRole));
    $this->actingAs($this->admin);

    $this->post("{$this->bright}/school/members/{$ownerMembership->public_id}/reinstate")->assertForbidden();
    $this->delete("{$this->bright}/school/members/{$headMembership->public_id}/roles/{$this->teacherRole->id}")->assertForbidden();
    $this->post("{$this->bright}/school/members/{$headMembership->public_id}/roles", ['role_id' => schoolRoleModel($this->school, SchoolRole::AdmissionsOfficer)->id])->assertForbidden();

    expect(inPlatform(fn () => SchoolMembership::query()->findOrFail($ownerMembership->id)->status))->toBe(MembershipStatus::Suspended)
        ->and(inSchool($this->school, fn () => $head->fresh()->getRoleNames()->sort()->values()->all()))->toBe([SchoolRole::Headteacher->value, SchoolRole::Teacher->value]);
});

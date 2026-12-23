<?php

use App\Enums\Permission;
use App\Enums\SchoolRole;
use App\Models\User;
use App\Services\Authorization\RoleManagementService;
use Illuminate\Auth\Access\AuthorizationException;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->bright = 'http://brightfuture.platform.test';
    $this->royal = 'http://royalacademy.platform.test';

    $this->admin = User::factory()->create();
    joinSchool($this->admin, $this->fixture['bright'], SchoolRole::SchoolAdministrator);
    $this->royalAdmin = User::factory()->create();
    joinSchool($this->royalAdmin, $this->fixture['royal'], SchoolRole::SchoolAdministrator);
});

it('does not carry a role from one school into another', function () {
    $user = User::factory()->create();
    joinSchool($user, $this->fixture['bright'], SchoolRole::Accountant);
    joinSchool($user, $this->fixture['royal'], SchoolRole::Teacher);

    expect(inSchool($this->fixture['bright'], fn () => $user->can('finance.manage')))->toBeTrue()
        ->and(inSchool($this->fixture['royal'], fn () => $user->can('finance.manage')))->toBeFalse()
        ->and(inSchool($this->fixture['royal'], fn () => $user->can('attendance.record')))->toBeTrue()
        ->and(inSchool($this->fixture['bright'], fn () => $user->can('attendance.record')))->toBeFalse();
});

it('grants nothing without a declared context', function () {
    $user = User::factory()->create();
    joinSchool($user, $this->fixture['bright'], SchoolRole::Headteacher);

    expect($user->can('students.view'))->toBeFalse();
});

it('creates custom roles scoped to one school', function () {
    $this->actingAs($this->admin)->post("{$this->bright}/school/roles", ['name' => 'Fee Clerk', 'permissions' => ['finance.view']])->assertRedirect();

    $names = fn ($school) => inSchool($school, fn () => app(RoleManagementService::class)->roles()->pluck('name')->all());

    expect($names($this->fixture['bright']))->toContain('Fee Clerk')
        ->and($names($this->fixture['royal']))->not->toContain('Fee Clerk');
});

it('cannot reach, edit or assign another school\'s role by its id', function () {
    $foreign = schoolRoleModel($this->fixture['royal'], SchoolRole::Accountant);
    $member = User::factory()->create();
    $membership = joinSchool($member, $this->fixture['bright']);

    $this->actingAs($this->admin)->put("{$this->bright}/school/roles/{$foreign->id}", ['name' => 'X', 'permissions' => []])->assertNotFound();
    $this->actingAs($this->admin)->post("{$this->bright}/school/members/{$membership->public_id}/roles", ['role_id' => $foreign->id])->assertNotFound();
});

it('keeps system roles fixed', function () {
    $role = schoolRoleModel($this->fixture['bright'], SchoolRole::Teacher);

    $this->actingAs($this->admin)->delete("{$this->bright}/school/roles/{$role->id}")->assertForbidden();
    $this->actingAs($this->admin)->put("{$this->bright}/school/roles/{$role->id}", ['name' => 'Renamed', 'permissions' => []])->assertForbidden();
    expect(Role::query()->whereKey($role->id)->value('name'))->toBe('Teacher');
});

it('refuses custom roles named like system roles', function () {
    $this->actingAs($this->admin)->post("{$this->bright}/school/roles", ['name' => 'proprietor', 'permissions' => []])->assertSessionHasErrors('name');
});

it('cannot put platform permissions on a school role', function () {
    $this->actingAs($this->admin)->post("{$this->bright}/school/roles", ['name' => 'Sneaky', 'permissions' => ['platform.dashboard.view']])
        ->assertSessionHasErrors('permissions');

    expect(Role::query()->where('name', 'Sneaky')->exists())->toBeFalse();
});

it('does not honour a platform permission that is attached to a school role directly in the database', function () {
    $user = User::factory()->create();
    joinSchool($user, $this->fixture['bright'], SchoolRole::Teacher);
    schoolRoleModel($this->fixture['bright'], SchoolRole::Teacher)->givePermissionTo('platform.dashboard.view');

    expect(inSchool($this->fixture['bright'], fn () => $user->can('platform.dashboard.view')))->toBeFalse()
        ->and(inPlatform(fn () => $user->can('platform.dashboard.view')))->toBeFalse();

    $this->actingAs($user)->get('http://admin.platform.test/platform')->assertForbidden();
});

it('refuses permissions the actor does not hold', function () {
    $this->actingAs($this->admin)->post("{$this->bright}/school/roles", ['name' => 'Finance Boss', 'permissions' => ['finance.manage']])->assertForbidden();
});

it('stops people without roles.manage from managing roles', function () {
    $teacher = User::factory()->create();
    joinSchool($teacher, $this->fixture['bright'], SchoolRole::Teacher);

    $this->actingAs($teacher)->post("{$this->bright}/school/roles", ['name' => 'Mine', 'permissions' => []])->assertForbidden();
    $this->actingAs($teacher)->get("{$this->bright}/school/access")->assertForbidden();
});

it('stops people assigning roles to themselves', function () {
    $membership = inSchool($this->fixture['bright'], fn () => $this->admin->memberships()->first());
    $role = schoolRoleModel($this->fixture['bright'], SchoolRole::Teacher);

    $this->actingAs($this->admin)->post("{$this->bright}/school/members/{$membership->public_id}/roles", ['role_id' => $role->id])->assertForbidden();
});

it('assigns and removes roles for active members and enforces the actor\'s own permissions', function () {
    $member = User::factory()->create();
    $membership = joinSchool($member, $this->fixture['bright'], SchoolRole::Teacher);
    $officer = schoolRoleModel($this->fixture['bright'], SchoolRole::AdmissionsOfficer);
    $accountant = schoolRoleModel($this->fixture['bright'], SchoolRole::Accountant);

    $this->actingAs($this->admin)->post("{$this->bright}/school/members/{$membership->public_id}/roles", ['role_id' => $officer->id])->assertRedirect();
    expect(inSchool($this->fixture['bright'], fn () => $member->fresh()->getRoleNames()->sort()->values()->all()))->toBe(['Admissions Officer', 'Teacher']);

    $this->actingAs($this->admin)->post("{$this->bright}/school/members/{$membership->public_id}/roles", ['role_id' => $accountant->id])->assertForbidden();

    $this->actingAs($this->admin)->delete("{$this->bright}/school/members/{$membership->public_id}/roles/{$officer->id}")->assertRedirect();
    expect(inSchool($this->fixture['bright'], fn () => $member->fresh()->getRoleNames()->all()))->toBe(['Teacher']);
});

it('only assigns roles to active members', function () {
    $member = User::factory()->create();
    $membership = joinSchool($member, $this->fixture['bright'], SchoolRole::Teacher, App\Enums\MembershipStatus::Suspended);
    $role = schoolRoleModel($this->fixture['bright'], SchoolRole::AdmissionsOfficer);

    $this->actingAs($this->admin)->post("{$this->bright}/school/members/{$membership->public_id}/roles", ['role_id' => $role->id])->assertSessionHasErrors('user');
});

it('refuses to assign a role of another school through the service', function () {
    $member = User::factory()->create();
    joinSchool($member, $this->fixture['bright']);
    $foreign = schoolRoleModel($this->fixture['royal'], SchoolRole::Teacher);

    expect(fn () => inSchool($this->fixture['bright'], fn () => app(RoleManagementService::class)->assign($this->admin, $member, $foreign)))
        ->toThrow(AuthorizationException::class);
});

it('deletes unused custom roles but not roles that are still assigned', function () {
    $this->actingAs($this->admin)->post("{$this->bright}/school/roles", ['name' => 'Fee Clerk', 'permissions' => ['finance.view']]);
    $role = Role::query()->where('name', 'Fee Clerk')->firstOrFail();
    $member = User::factory()->create();
    $membership = joinSchool($member, $this->fixture['bright'], SchoolRole::Teacher);

    $this->actingAs($this->admin)->post("{$this->bright}/school/members/{$membership->public_id}/roles", ['role_id' => $role->id]);
    $this->actingAs($this->admin)->delete("{$this->bright}/school/roles/{$role->id}")->assertSessionHasErrors('role');

    $this->actingAs($this->admin)->delete("{$this->bright}/school/members/{$membership->public_id}/roles/{$role->id}");
    $this->actingAs($this->admin)->delete("{$this->bright}/school/roles/{$role->id}")->assertRedirect();
    expect(Role::query()->where('name', 'Fee Clerk')->exists())->toBeFalse();
});

it('keeps the permission catalogue split between school and platform', function () {
    expect(collect(Permission::school())->every(fn (Permission $p) => ! str_starts_with($p->value, 'platform.')))->toBeTrue()
        ->and(collect(Permission::platform())->every(fn (Permission $p) => str_starts_with($p->value, 'platform.')))->toBeTrue();
});

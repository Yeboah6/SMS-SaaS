<?php

use App\Enums\SchoolRole;
use App\Models\User;
use App\Services\Tenancy\SchoolContext;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->bright = 'http://brightfuture.platform.test';
    $this->royal = 'http://royalacademy.platform.test';
});

it('does not leak permissions when switching between school domains', function () {
    $user = User::factory()->create();
    joinSchool($user, $this->fixture['bright'], SchoolRole::Accountant);
    joinSchool($user, $this->fixture['royal'], SchoolRole::Teacher);

    foreach ([$this->bright, $this->royal, $this->bright, $this->royal] as $host) {
        $this->actingAs($user)->get("{$host}/portal");
    }

    $this->actingAs($user)->get("{$this->royal}/portal")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('authorization.roles', ['Teacher'])->where('authorization.permissions', fn ($p) => collect($p)->contains('attendance.record') && ! collect($p)->contains('finance.manage')));

    $this->actingAs($user)->get("{$this->bright}/school")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('authorization.roles', ['Accountant'])->where('authorization.permissions', fn ($p) => collect($p)->contains('finance.manage') && ! collect($p)->contains('attendance.record')));
});

it('resets the permission team after each request', function () {
    $user = User::factory()->create();
    joinSchool($user, $this->fixture['bright'], SchoolRole::Headteacher);

    $this->actingAs($user)->get("{$this->bright}/school")->assertOk();

    expect(app(PermissionRegistrar::class)->getPermissionsTeamId())->toBeNull()
        ->and(app(SchoolContext::class)->isUnset())->toBeTrue();
});

it('follows the tenant context with the permission team', function () {
    $context = app(SchoolContext::class);
    $registrar = app(PermissionRegistrar::class);

    $context->runAs($this->fixture['bright'], function () use ($registrar) {
        expect($registrar->getPermissionsTeamId())->toBe($this->fixture['bright']->id);
    });
    $context->runAs($this->fixture['royal'], function () use ($registrar) {
        expect($registrar->getPermissionsTeamId())->toBe($this->fixture['royal']->id);
    });
    $context->runAsPlatform(function () use ($registrar) {
        expect($registrar->getPermissionsTeamId())->toBe(0);
    });

    expect($registrar->getPermissionsTeamId())->toBeNull();
});

it('does not reuse cached roles when the same user object moves between schools', function () {
    $user = User::factory()->create();
    joinSchool($user, $this->fixture['bright'], SchoolRole::Accountant);
    joinSchool($user, $this->fixture['royal'], SchoolRole::Teacher);

    $names = fn ($school) => inSchool($school, fn () => $user->getRoleNames()->all());

    expect($names($this->fixture['bright']))->toBe(['Accountant'])
        ->and($names($this->fixture['royal']))->toBe(['Teacher'])
        ->and($names($this->fixture['bright']))->toBe(['Accountant']);
});

it('keeps one user\'s permissions away from the next user in the same process', function () {
    $admin = User::factory()->create();
    joinSchool($admin, $this->fixture['bright'], SchoolRole::SchoolAdministrator);
    $teacher = User::factory()->create();
    joinSchool($teacher, $this->fixture['bright'], SchoolRole::Teacher);

    $this->actingAs($admin)->get("{$this->bright}/school/access")->assertOk();
    $this->actingAs($teacher)->get("{$this->bright}/school/access")->assertForbidden();
    $this->actingAs($teacher)->get("{$this->bright}/portal")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('authorization.permissions', fn ($p) => ! collect($p)->contains('users.manage')));
});

it('does not grant a permission when no context has been declared', function () {
    $user = User::factory()->create();
    joinSchool($user, $this->fixture['bright'], SchoolRole::Headteacher);

    expect($user->can('students.view'))->toBeFalse()
        ->and($user->hasPermissionTo('students.view'))->toBeFalse();
});

it('keeps tenant isolation intact for the authorization tables', function () {
    $admin = User::factory()->create();
    joinSchool($admin, $this->fixture['bright'], SchoolRole::SchoolAdministrator);
    $other = User::factory()->create(['email' => 'royal.teacher@example.test']);
    joinSchool($other, $this->fixture['royal'], SchoolRole::Teacher);

    $this->actingAs($admin)->get("{$this->bright}/school/access")
        ->assertInertia(fn (Assert $page) => $page
            ->where('roles', fn ($roles) => collect($roles)->count() === 15)
            ->where('members', fn ($members) => collect($members)->pluck('email')->doesntContain('royal.teacher@example.test')));
});

it('does not trust a school id sent in the request', function () {
    $user = User::factory()->create();
    joinSchool($user, $this->fixture['royal'], SchoolRole::Headteacher);

    $this->actingAs($user)->withHeaders(['X-School' => $this->fixture['royal']->public_id])
        ->get("{$this->bright}/school?school_id={$this->fixture['royal']->id}")->assertForbidden();
});

<?php

use App\Enums\Permission;
use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Models\User;
use App\Services\Authorization\PermissionSynchroniser;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->admin = 'http://admin.platform.test/platform';
});

$routes = ['', '/schools', '/schools/create', '/users', '/users/create', '/roles', '/notifications', '/activity', '/support', '/support/create', '/settings'];

it('redirects guests to sign in on every platform page', function (string $path) {
    $this->get("{$this->admin}{$path}")->assertRedirect();
    $this->assertGuest();
})->with($routes);

it('does not let school administrators into platform administration', function (string $path) {
    $user = User::factory()->create();
    joinSchool($user, $this->fixture['bright'], SchoolRole::Proprietor);

    $this->actingAs($user)->get("{$this->admin}{$path}")->assertForbidden();
})->with($routes);

it('does not accept school permissions for platform routes', function () {
    $user = User::factory()->create();
    joinSchool($user, $this->fixture['bright'], SchoolRole::Headteacher);
    $role = schoolRoleModel($this->fixture['bright'], SchoolRole::Headteacher);

    expect($role->hasPermissionTo('users.manage'))->toBeTrue();

    $this->actingAs($user)->get("{$this->admin}/users")->assertForbidden();
});

it('hides platform pages from school domains', function () {
    $this->actingAs(makePlatformUser())->get('http://brightfuture.platform.test/platform/schools')->assertNotFound();
});

it('lets each platform role reach only its own sections', function (PlatformRole $role, string $path, int $status) {
    $this->actingAs(makePlatformUser($role))->get("{$this->admin}{$path}")->assertStatus($status);
})->with([
    'super admin settings' => [PlatformRole::SuperAdmin, '/settings', 200],
    'saas admin settings' => [PlatformRole::SaasAdministrator, '/settings', 200],
    'saas admin users' => [PlatformRole::SaasAdministrator, '/users', 200],
    'saas admin cannot add admins' => [PlatformRole::SaasAdministrator, '/users/create', 403],
    'support admin support' => [PlatformRole::SupportAdministrator, '/support', 200],
    'support admin settings' => [PlatformRole::SupportAdministrator, '/settings', 403],
    'support admin users' => [PlatformRole::SupportAdministrator, '/users', 403],
    'billing admin schools' => [PlatformRole::BillingAdministrator, '/schools', 200],
    'billing admin support' => [PlatformRole::BillingAdministrator, '/support', 403],
    'billing admin new school' => [PlatformRole::BillingAdministrator, '/schools/create', 403],
    'sales admin schools' => [PlatformRole::SalesAdministrator, '/schools', 200],
    'sales admin activity' => [PlatformRole::SalesAdministrator, '/activity', 403],
    'sales admin notifications' => [PlatformRole::SalesAdministrator, '/notifications', 200],
    'sales admin roles' => [PlatformRole::SalesAdministrator, '/roles', 403],
]);

it('rejects mutating requests from users without the permission', function () {
    $sales = makePlatformUser(PlatformRole::SalesAdministrator);

    $this->actingAs($sales)->post("{$this->admin}/schools", ['name' => 'X'])->assertForbidden();
    $this->actingAs($sales)->post("{$this->admin}/schools/{$this->fixture['bright']->public_id}/suspend", ['reason' => 'because'])->assertForbidden();
    $this->actingAs($sales)->put("{$this->admin}/settings", [])->assertForbidden();
    $this->actingAs($sales)->post("{$this->admin}/users", ['name' => 'X', 'email' => 'x@example.test', 'role' => 'Super Admin'])->assertForbidden();
});

it('gives permissions that are new in a release only to roles whose defaults include them', function () {
    $saas = Role::query()->where('name', 'SaaS Administrator')->where('school_id', 0)->firstOrFail();
    $saas->revokePermissionTo('platform.activity.view');

    $synchroniser = app(PermissionSynchroniser::class);
    $synchroniser->grantNewDefaults([]);
    $synchroniser->grantNewDefaults(['platform.users.view']);

    expect($saas->fresh()->hasPermissionTo('platform.activity.view'))->toBeFalse()
        ->and(Role::query()->where('name', 'Sales Administrator')->where('school_id', 0)->firstOrFail()->hasPermissionTo('platform.users.view'))->toBeFalse();
});

it('keeps the platform permission catalogue free of school permissions', function () {
    foreach (PlatformRole::cases() as $role) {
        expect(collect($role->permissions())->every(fn (Permission $p) => $p->isPlatform()))->toBeTrue();
    }
});

it('brings an existing installation up to date with access:sync without undoing customisations', function () {
    $saas = Role::query()->where('name', 'SaaS Administrator')->where('school_id', 0)->firstOrFail();
    $saas->revokePermissionTo('platform.dashboard.view');
    Spatie\Permission\Models\Permission::query()->where('name', 'platform.activity.view')->delete();
    app(Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

    $this->artisan('access:sync')->expectsOutputToContain('platform.activity.view')->assertSuccessful();

    expect($saas->fresh()->hasPermissionTo('platform.activity.view'))->toBeTrue()
        ->and($saas->fresh()->hasPermissionTo('platform.dashboard.view'))->toBeFalse();

    $this->artisan('access:sync')->expectsOutputToContain('up to date')->assertSuccessful();
});

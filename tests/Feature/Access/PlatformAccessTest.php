<?php

use App\Enums\Permission;
use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Models\User;
use App\Services\Authorization\PlatformAccess;
use App\Services\Authorization\PlatformRoleService;
use Illuminate\Auth\Access\AuthorizationException;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->admin = 'http://admin.platform.test';
    $this->bright = 'http://brightfuture.platform.test';
});

it('lets a platform user with the right permission open platform routes', function () {
    $this->actingAs(makePlatformUser())->get("{$this->admin}/platform")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('platform/dashboard')->where('authorization.isPlatformUser', true)->where('authorization.roles.0', 'Super Admin'));
});

it('sends guests to the sign-in page', function () {
    $this->get("{$this->admin}/platform")->assertRedirect("{$this->admin}/login");
});

it('rejects ordinary school users on platform routes', function () {
    $user = User::factory()->create();
    joinSchool($user, $this->fixture['bright'], SchoolRole::Proprietor);

    $this->actingAs($user)->get("{$this->admin}/platform")->assertForbidden();
});

it('does not turn a school proprietor into a Super Admin', function () {
    $owner = User::factory()->create();
    joinSchool($owner, $this->fixture['bright'], SchoolRole::Proprietor);
    $platform = app(PlatformAccess::class);

    expect($platform->can($owner, Permission::PlatformDashboardView))->toBeFalse()
        ->and($platform->can($owner, Permission::PlatformBillingManage))->toBeFalse()
        ->and($platform->hasAnyPlatformPermission($owner))->toBeFalse();
});

it('keeps platform routes off school domains even for a Super Admin', function () {
    $superAdmin = makePlatformUser();
    joinSchool($superAdmin, $this->fixture['bright'], SchoolRole::Headteacher);

    $this->actingAs($superAdmin)->get("{$this->bright}/platform")->assertNotFound();
});

it('does not give a platform user school access without a membership', function () {
    $this->actingAs(makePlatformUser())->get("{$this->bright}/school")->assertForbidden();
});

it('does not count platform permissions inside a school', function () {
    $superAdmin = makePlatformUser();
    joinSchool($superAdmin, $this->fixture['bright'], SchoolRole::Teacher);

    expect(inSchool($this->fixture['bright'], fn () => $superAdmin->can('platform.dashboard.view')))->toBeFalse()
        ->and(inPlatform(fn () => $superAdmin->can('platform.dashboard.view')))->toBeTrue()
        ->and(inPlatform(fn () => $superAdmin->can('students.view')))->toBeFalse();
});

it('maps each platform role to its own permissions', function (PlatformRole $role, array $can, array $cannot) {
    $user = makePlatformUser($role);
    $platform = app(PlatformAccess::class);

    foreach ($can as $permission) {
        expect($platform->can($user, $permission))->toBeTrue();
    }
    foreach ($cannot as $permission) {
        expect($platform->can($user, $permission))->toBeFalse();
    }
})->with([
    'billing' => [PlatformRole::BillingAdministrator, ['platform.billing.manage', 'platform.subscriptions.view'], ['platform.admins.manage', 'platform.schools.manage', 'platform.support.manage']],
    'support' => [PlatformRole::SupportAdministrator, ['platform.support.manage'], ['platform.billing.manage', 'platform.admins.manage']],
    'sales' => [PlatformRole::SalesAdministrator, ['platform.subscriptions.view'], ['platform.billing.manage', 'platform.support.manage', 'platform.admins.manage']],
    'saas' => [PlatformRole::SaasAdministrator, ['platform.schools.manage', 'platform.settings.manage'], ['platform.admins.manage', 'platform.billing.manage']],
    'super' => [PlatformRole::SuperAdmin, ['platform.admins.manage', 'platform.billing.manage', 'platform.dashboard.view'], ['students.view']],
]);

it('lets only a platform administrator with admins.manage assign platform roles', function () {
    $super = makePlatformUser();
    $target = User::factory()->create();
    $service = app(PlatformRoleService::class);

    $service->assign($super, $target, PlatformRole::BillingAdministrator);

    expect(app(PlatformAccess::class)->can($target, Permission::PlatformBillingManage))->toBeTrue();

    $support = makePlatformUser(PlatformRole::SupportAdministrator);
    expect(fn () => $service->assign($support, User::factory()->create(), PlatformRole::SalesAdministrator))->toThrow(AuthorizationException::class);
});

it('stops a school proprietor from assigning platform roles', function () {
    $owner = User::factory()->create();
    joinSchool($owner, $this->fixture['bright'], SchoolRole::Proprietor);

    expect(fn () => app(PlatformRoleService::class)->assign($owner, User::factory()->create(), PlatformRole::SupportAdministrator))
        ->toThrow(AuthorizationException::class);
});

it('stops people changing their own platform roles and removing the last Super Admin', function () {
    $super = makePlatformUser();
    $service = app(PlatformRoleService::class);

    expect(fn () => $service->assign($super, $super, PlatformRole::BillingAdministrator))->toThrow(AuthorizationException::class);

    $second = makePlatformUser();
    $service->remove($super, $second, PlatformRole::SuperAdmin);

    expect(fn () => $service->remove($second, $super, PlatformRole::SuperAdmin))->toThrow(AuthorizationException::class);
});

it('keeps platform roles from being assigned to suspended accounts', function () {
    $super = makePlatformUser();

    expect(fn () => app(PlatformRoleService::class)->assign($super, User::factory()->suspended()->create(), PlatformRole::SalesAdministrator))
        ->toThrow(AuthorizationException::class);
});

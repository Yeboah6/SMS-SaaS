<?php

use App\Enums\Permission;
use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Models\Platform\School;
use App\Models\User;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\Models\Role;

it('creates the first Super Admin from the command line only', function () {
    $this->artisan('platform:create-super-admin', ['email' => 'owner@kekstudios.test', '--name' => 'Owner', '--generate-password' => true])
        ->expectsOutputToContain('Super Admin ready')
        ->expectsOutputToContain('Generated password')
        ->assertSuccessful();

    $user = User::where('email', 'owner@kekstudios.test')->firstOrFail();

    expect($user->isActive())->toBeTrue()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and(inPlatform(fn () => $user->getRoleNames()->all()))->toBe(['Super Admin'])
        ->and(inPlatform(fn () => $user->can('platform.admins.manage')))->toBeTrue();

    $this->actingAs($user)->get('http://admin.platform.test/platform')->assertOk();
});

it('does not store the generated password in clear text', function () {
    $this->artisan('platform:create-super-admin', ['email' => 'owner@kekstudios.test', '--generate-password' => true])->assertSuccessful();

    expect(User::where('email', 'owner@kekstudios.test')->value('password'))->toStartWith('$2y$');
});

it('refuses to create a second Super Admin unless forced', function () {
    $this->artisan('platform:create-super-admin', ['email' => 'owner@kekstudios.test', '--generate-password' => true])->assertSuccessful();

    $this->artisan('platform:create-super-admin', ['email' => 'second@kekstudios.test', '--generate-password' => true])->assertFailed();
    expect(User::where('email', 'second@kekstudios.test')->exists())->toBeFalse();

    $this->artisan('platform:create-super-admin', ['email' => 'second@kekstudios.test', '--generate-password' => true, '--force' => true])->assertSuccessful();
});

it('rejects an invalid email address', function () {
    $this->artisan('platform:create-super-admin', ['email' => 'not-an-email', '--generate-password' => true])->assertFailed();
});

it('has no web route that creates accounts or platform administrators', function () {
    expect(Route::has('register'))->toBeFalse();

    // /register is the Phase 8 school registration: it needs a school and creates nothing until the emailed link is opened.
    $this->post('/register', ['email' => 'x@example.test', 'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password'])->assertSessionHasErrors();
    expect(User::where('email', 'x@example.test')->exists())->toBeFalse();
});

it('seeds the permission catalogue and platform roles idempotently', function () {
    $this->seed(AccessControlSeeder::class);
    $this->seed(AccessControlSeeder::class);

    expect(PermissionModel::count())->toBe(count(Permission::cases()))
        ->and(Role::where('school_id', 0)->pluck('name')->sort()->values()->all())->toBe(collect(PlatformRole::values())->sort()->values()->all());
});

it('gives every school its own copy of the system roles', function () {
    $fixture = twoSchools();

    foreach ([$fixture['bright'], $fixture['royal']] as $school) {
        expect(Role::where('school_id', $school->id)->pluck('name')->sort()->values()->all())->toBe(collect(SchoolRole::values())->sort()->values()->all());
    }

    expect(schoolRoleModel($fixture['bright'], SchoolRole::Teacher)->id)->not->toBe(schoolRoleModel($fixture['royal'], SchoolRole::Teacher)->id);
});

it('creates roles for new schools and leaves customisations alone when seeding again', function () {
    $fixture = twoSchools();
    $accountant = schoolRoleModel($fixture['bright'], SchoolRole::Accountant);
    $accountant->revokePermissionTo('finance.manage');

    $late = inPlatform(fn () => School::factory()->active()->create(['slug' => 'latecomer']));
    $this->seed(AccessControlSeeder::class);

    expect(schoolRoleModel($fixture['bright'], SchoolRole::Accountant)->fresh()->hasPermissionTo('finance.manage'))->toBeFalse()
        ->and(Role::where('school_id', $late->id)->count())->toBe(count(SchoolRole::cases()))
        ->and(Role::where('school_id', $fixture['bright']->id)->count())->toBe(count(SchoolRole::cases()));
});

it('applies a sensible initial permission mapping', function () {
    $fixture = twoSchools();
    $perms = fn (SchoolRole $role) => schoolRoleModel($fixture['bright'], $role)->permissions->pluck('name')->all();

    expect($perms(SchoolRole::Accountant))->toContain('finance.manage')->not->toContain('students.delete')
        ->and($perms(SchoolRole::Teacher))->toContain('attendance.record')->not->toContain('finance.view')
        ->and($perms(SchoolRole::Parent))->toBe(['portal.access'])
        ->and($perms(SchoolRole::Proprietor))->toHaveCount(count(Permission::school()))
        ->and($perms(SchoolRole::Proprietor))->not->toContain('platform.dashboard.view');

    foreach (SchoolRole::cases() as $role) {
        expect(collect($perms($role))->filter(fn ($p) => str_starts_with($p, 'platform.')))->toBeEmpty();
    }
});

it('gives platform roles only platform permissions', function () {
    twoSchools();

    foreach (PlatformRole::cases() as $role) {
        $names = Role::where('name', $role->value)->where('school_id', 0)->firstOrFail()->permissions->pluck('name');

        expect($names->every(fn ($n) => str_starts_with($n, 'platform.')))->toBeTrue();
    }
});

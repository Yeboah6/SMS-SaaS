<?php

use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Enums\UserStatus;
use App\Models\Audit\PlatformAuditLog;
use App\Models\User;
use App\Services\Authorization\PlatformAccess;
use Illuminate\Auth\Notifications\ResetPassword;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->host = 'http://admin.platform.test/platform';
    $this->super = makePlatformUser(PlatformRole::SuperAdmin, User::factory()->create(['name' => 'Sam Super', 'email' => 'sam@kek.test']));
});

it('lists only people with platform access', function () {
    makePlatformUser(PlatformRole::SupportAdministrator, User::factory()->create(['name' => 'Sue Support', 'email' => 'sue@kek.test']));
    $schoolUser = User::factory()->create(['email' => 'school.person@example.test']);
    joinSchool($schoolUser, $this->fixture['bright'], SchoolRole::Proprietor);

    $this->actingAs($this->super)->get("{$this->host}/users")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('platform/users/index')
        ->where('users.meta.total', 2)
        ->where('users.data', fn ($rows) => collect($rows)->pluck('email')->sort()->values()->all() === ['sam@kek.test', 'sue@kek.test']));
});

it('filters and searches platform users', function () {
    makePlatformUser(PlatformRole::SupportAdministrator, User::factory()->create(['name' => 'Sue Support', 'email' => 'sue@kek.test']));
    $suspended = makePlatformUser(PlatformRole::SalesAdministrator, User::factory()->suspended()->create(['name' => 'Sol Sales']));

    $get = fn (string $q) => $this->actingAs($this->super)->get("{$this->host}/users?{$q}");

    $get('q=sue')->assertInertia(fn (Assert $p) => $p->where('users.meta.total', 1));
    $get('role=Support+Administrator')->assertInertia(fn (Assert $p) => $p->where('users.meta.total', 1)->where('users.data.0.name', 'Sue Support'));
    $get('status=suspended')->assertInertia(fn (Assert $p) => $p->where('users.meta.total', 1)->where('users.data.0.email', $suspended->email));
    $get('role=Hacker')->assertSessionHasErrors('role');
});

it('adds a platform administrator, sends a password-setup email and audits it', function () {
    Notification::fake();

    $this->actingAs($this->super)->post("{$this->host}/users", ['name' => 'Bea Billing', 'email' => 'Bea@Kek.Test', 'role' => 'Billing Administrator'])->assertRedirect();

    $user = User::where('email', 'bea@kek.test')->firstOrFail();
    $log = inPlatform(fn () => PlatformAuditLog::where('action', 'platform.user.created')->firstOrFail());

    expect($user->isActive())->toBeTrue()
        ->and(inPlatform(fn () => $user->getRoleNames()->all()))->toBe(['Billing Administrator'])
        ->and(app(PlatformAccess::class)->can($user, 'platform.billing.manage'))->toBeTrue()
        ->and($log->user_id)->toBe($this->super->id)
        ->and($log->metadata)->toBe(['role' => 'Billing Administrator']);
    Notification::assertSentTo($user, ResetPassword::class);
});

it('cannot sign in with a password nobody knows until the administrator sets one', function () {
    Notification::fake();
    $this->actingAs($this->super)->post("{$this->host}/users", ['name' => 'Bea Billing', 'email' => 'bea@kek.test', 'role' => 'Billing Administrator']);
    auth()->logout();

    $this->post('/login', ['email' => 'bea@kek.test', 'password' => 'password'])->assertSessionHasErrors('email');
    $this->assertGuest();
});

it('gives an existing account platform access without touching its password', function () {
    Notification::fake();
    $existing = User::factory()->create(['email' => 'already@example.test']);
    $hash = $existing->password;

    $this->actingAs($this->super)->post("{$this->host}/users", ['name' => 'Ignored', 'email' => 'already@example.test', 'role' => 'Sales Administrator']);

    expect($existing->fresh()->password)->toBe($hash)
        ->and(inPlatform(fn () => $existing->fresh()->getRoleNames()->all()))->toBe(['Sales Administrator']);
    Notification::assertNothingSent();
});

it('only lets people with admins.manage add administrators or assign roles', function () {
    $saas = makePlatformUser(PlatformRole::SaasAdministrator);
    $target = makePlatformUser(PlatformRole::SalesAdministrator);

    $this->actingAs($saas)->post("{$this->host}/users", ['name' => 'X', 'email' => 'x@kek.test', 'role' => 'Sales Administrator'])->assertForbidden();
    $this->actingAs($saas)->post("{$this->host}/users/{$target->id}/roles", ['role' => 'Support Administrator'])->assertForbidden();
});

it('assigns and removes platform roles', function () {
    $target = makePlatformUser(PlatformRole::SalesAdministrator);

    $this->actingAs($this->super)->post("{$this->host}/users/{$target->id}/roles", ['role' => 'Support Administrator'])->assertRedirect();
    expect(inPlatform(fn () => $target->fresh()->getRoleNames()->sort()->values()->all()))->toBe(['Sales Administrator', 'Support Administrator']);

    $this->actingAs($this->super)->delete("{$this->host}/users/{$target->id}/roles/Sales%20Administrator")->assertRedirect();
    expect(inPlatform(fn () => $target->fresh()->getRoleNames()->all()))->toBe(['Support Administrator']);

    $this->actingAs($this->super)->delete("{$this->host}/users/{$target->id}/roles/Support%20Administrator")->assertSessionHasErrors('role');
});

it('rejects unknown roles and self-service role changes', function () {
    $this->actingAs($this->super)->post("{$this->host}/users", ['name' => 'X', 'email' => 'x@kek.test', 'role' => 'Emperor'])->assertSessionHasErrors('role');
    $this->actingAs($this->super)->post("{$this->host}/users/{$this->super->id}/roles", ['role' => 'Billing Administrator'])->assertForbidden();
});

it('prevents privilege escalation to or over a Super Admin', function () {
    $saas = makePlatformUser(PlatformRole::SaasAdministrator);
    $other = makePlatformUser(PlatformRole::SalesAdministrator);

    $this->actingAs($saas)->post("{$this->host}/users/{$other->id}/status", ['status' => 'suspended'])->assertRedirect();
    expect($other->fresh()->status)->toBe(UserStatus::Suspended);

    $this->actingAs($saas)->post("{$this->host}/users/{$this->super->id}/status", ['status' => 'suspended'])->assertForbidden();
    expect($this->super->fresh()->status)->toBe(UserStatus::Active);

    $this->actingAs($saas)->post("{$this->host}/users/{$saas->id}/status", ['status' => 'suspended'])->assertForbidden();
});

it('offers only roles the viewer could actually grant', function () {
    $target = makePlatformUser(PlatformRole::SalesAdministrator);

    $this->actingAs($this->super)->get("{$this->host}/users/{$target->id}")->assertInertia(fn (Assert $page) => $page->has('roles', 5)->where('can.assignRoles', true));

    $saas = makePlatformUser(PlatformRole::SaasAdministrator);
    $this->actingAs($saas)->get("{$this->host}/users/{$target->id}")->assertInertia(fn (Assert $page) => $page->where('can.assignRoles', false)->where('can.manageAccount', true));
});

it('suspends and reactivates a platform account, signing the person out', function () {
    $target = makePlatformUser(PlatformRole::SupportAdministrator);

    $this->actingAs($this->super)->post("{$this->host}/users/{$target->id}/status", ['status' => 'suspended'])->assertRedirect();
    $this->actingAs($target->fresh())->get("{$this->host}/support")->assertRedirectContains('/login');

    $this->post('/login', ['email' => $target->email, 'password' => 'password'])->assertSessionHasErrors('email');

    $this->actingAs($this->super)->post("{$this->host}/users/{$target->id}/status", ['status' => 'active']);
    expect($target->fresh()->isActive())->toBeTrue()
        ->and(inPlatform(fn () => PlatformAuditLog::whereIn('action', ['platform.user.suspended', 'platform.user.reactivated'])->count()))->toBe(2);
});

it('does not reveal school users through the platform user pages', function () {
    $schoolUser = User::factory()->create();
    joinSchool($schoolUser, $this->fixture['bright'], SchoolRole::Proprietor);

    $this->actingAs($this->super)->get("{$this->host}/users/{$schoolUser->id}")->assertNotFound();
    $this->actingAs($this->super)->post("{$this->host}/users/{$schoolUser->id}/status", ['status' => 'suspended'])->assertNotFound();
    expect($schoolUser->fresh()->isActive())->toBeTrue();
});

it('shows the roles and permissions page read-only and separate from school roles', function () {
    $this->actingAs($this->super)->get("{$this->host}/roles")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('platform/roles/index')
        ->has('roles', 5)
        ->where('roles', fn ($roles) => collect($roles)->every(fn ($r) => collect($r['permissions'])->every(fn ($p) => str_starts_with($p, 'platform.'))))
        ->where('permissions', fn ($permissions) => collect($permissions)->every(fn ($p) => str_starts_with($p, 'platform.'))));

    $this->actingAs($this->super)->put("{$this->host}/roles", [])->assertStatus(405);
});

it('keeps the CLI Super Admin command available', function () {
    $this->artisan('platform:create-super-admin', ['email' => 'cli@kek.test', '--generate-password' => true, '--force' => true])->assertSuccessful();

    expect(User::where('email', 'cli@kek.test')->exists())->toBeTrue();
});

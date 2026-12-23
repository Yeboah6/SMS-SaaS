<?php

use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Models\Audit\PlatformAuditLog;
use App\Models\Audit\SchoolAuditLog;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Authorization\InvitationService;
use App\Services\Authorization\PlatformRoleService;
use Illuminate\Support\Facades\Auth;

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->bright = 'http://brightfuture.platform.test';
    $this->admin = User::factory()->create();
    joinSchool($this->admin, $this->fixture['bright'], SchoolRole::SchoolAdministrator);
});

it('records invitation, role and membership events in the school audit log', function () {
    Notification::fake();
    $this->actingAs($this->admin)->post("{$this->bright}/school/roles", ['name' => 'Fee Clerk', 'permissions' => ['finance.view']]);
    [, $token] = inSchool($this->fixture['bright'], fn () => app(InvitationService::class)->create($this->admin, 'new@example.test', schoolRoleModel($this->fixture['bright'], SchoolRole::Teacher), $this->bright));

    // The invitee accepts as a guest: signed in as the administrator, it would be refused as someone else's invitation.
    Auth::logout();
    $this->post("{$this->bright}/invitations/{$token}/accept", ['name' => 'New', 'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password'])
        ->assertSessionHasNoErrors()->assertRedirect('/school');

    $logs = inSchool($this->fixture['bright'], fn () => SchoolAuditLog::query()->orderBy('id')->get());
    $actions = $logs->pluck('action')->all();

    expect($actions)->toContain('role.created', 'invitation.created', 'invitation.accepted', 'membership.invited', 'membership.activated')
        ->and($logs->firstWhere('action', 'role.created')->user_id)->toBe($this->admin->id)
        ->and($logs->every(fn ($log) => $log->school_id === $this->fixture['bright']->id))->toBeTrue();
});

it('never stores passwords or raw tokens in the audit trail', function () {
    Notification::fake();
    [, $token] = inSchool($this->fixture['bright'], fn () => app(InvitationService::class)->create($this->admin, 'new@example.test', schoolRoleModel($this->fixture['bright'], SchoolRole::Teacher), $this->bright));
    $this->post("{$this->bright}/invitations/{$token}/accept", ['name' => 'New', 'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password']);

    $dump = json_encode(inPlatform(fn () => [SchoolAuditLog::withoutSchoolScope()->get()->toArray(), PlatformAuditLog::all()->toArray()]));

    expect($dump)->not->toContain($token)->not->toContain('a-strong-password')->not->toContain(hash('sha256', $token));
});

it('drops secret-looking metadata keys', function () {
    inSchool($this->fixture['bright'], fn () => app(AuditLogger::class)->record('test.event', null, ['password' => 'x', 'invite_token' => 'y', 'nested' => ['secret_key' => 'z', 'ok' => 1], 'plain' => 'kept']));

    $log = inSchool($this->fixture['bright'], fn () => SchoolAuditLog::where('action', 'test.event')->firstOrFail());

    expect($log->metadata)->toBe(['nested' => ['ok' => 1], 'plain' => 'kept']);
});

it('records platform role changes in the platform audit log', function () {
    $super = makePlatformUser();
    $target = User::factory()->create();

    app(PlatformRoleService::class)->assign($super, $target, PlatformRole::SalesAdministrator);

    $log = inPlatform(fn () => PlatformAuditLog::where('action', 'platform.role.assigned')->firstOrFail());

    expect($log->user_id)->toBe($super->id)
        ->and($log->auditable_id)->toBe($target->id)
        ->and($log->metadata)->toBe(['role' => 'Sales Administrator']);
});

it('keeps each school\'s audit trail private to that school', function () {
    inSchool($this->fixture['royal'], fn () => app(AuditLogger::class)->record('royal.only', null, [], null, $this->admin));

    expect(inSchool($this->fixture['bright'], fn () => SchoolAuditLog::where('action', 'royal.only')->count()))->toBe(0)
        ->and(inSchool($this->fixture['royal'], fn () => SchoolAuditLog::where('action', 'royal.only')->count()))->toBe(1);
});

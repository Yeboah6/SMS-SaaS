<?php

use App\Enums\InvitationStatus;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Exceptions\Access\InvitationException;
use App\Models\Access\SchoolInvitation;
use App\Models\Access\SchoolMembership;
use App\Models\User;
use App\Notifications\SchoolInvitationNotification;
use App\Services\Authorization\InvitationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Notifications\AnonymousNotifiable;

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->bright = 'http://brightfuture.platform.test';
    $this->royal = 'http://royalacademy.platform.test';
    $this->admin = User::factory()->create();
    joinSchool($this->admin, $this->fixture['bright'], SchoolRole::SchoolAdministrator);
    $this->role = schoolRoleModel($this->fixture['bright'], SchoolRole::Teacher);

    /** Creates an invitation as the school admin and returns [invitation, token]. */
    $this->invite = fn (string $email = 'new.teacher@example.test', $role = null) => inSchool($this->fixture['bright'], fn () => app(InvitationService::class)
        ->create($this->admin, $email, $role ?? $this->role, $this->bright));
});

it('creates an invitation, stores only the hash and emails the link', function () {
    Notification::fake();

    [$invitation, $token] = ($this->invite)();

    expect($invitation->token_hash)->toBe(hash('sha256', $token))
        ->and($invitation->token_hash)->not->toContain($token)
        ->and(strlen($token))->toBe(64)
        ->and($invitation->status)->toBe(InvitationStatus::Pending)
        ->and($invitation->expires_at->isFuture())->toBeTrue()
        ->and(DB::table('school_invitations')->where('token_hash', $token)->exists())->toBeFalse();

    Notification::assertSentOnDemand(SchoolInvitationNotification::class, function (SchoolInvitationNotification $n, array $channels, AnonymousNotifiable $notifiable) use ($token) {
        return $notifiable->routes['mail'] === 'new.teacher@example.test' && $n->url === "{$this->bright}/invitations/{$token}";
    });
});

it('creates an invitation through the interface for people with users.manage', function () {
    Notification::fake();

    $this->actingAs($this->admin)->post("{$this->bright}/school/invitations", ['email' => 'a@example.test', 'role_id' => $this->role->id])->assertRedirect();

    expect(inSchool($this->fixture['bright'], fn () => SchoolInvitation::count()))->toBe(1);

    $teacher = User::factory()->create();
    joinSchool($teacher, $this->fixture['bright'], SchoolRole::Teacher);
    $this->actingAs($teacher)->post("{$this->bright}/school/invitations", ['email' => 'b@example.test', 'role_id' => $this->role->id])->assertForbidden();
});

it('lets a new person create an account through the invitation', function () {
    Notification::fake();
    [, $token] = ($this->invite)('new.teacher@example.test');

    $this->post("{$this->bright}/invitations/{$token}/accept", [
        'name' => 'Ama Owusu', 'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password',
    ])->assertRedirectContains('/school');

    $user = User::where('email', 'new.teacher@example.test')->firstOrFail();

    expect($user->email_verified_at)->not->toBeNull()
        ->and(Hash::check('a-strong-password', $user->password))->toBeTrue()
        ->and(inSchool($this->fixture['bright'], fn () => $user->getRoleNames()->all()))->toBe(['Teacher'])
        ->and(inSchool($this->fixture['bright'], fn () => SchoolMembership::where('user_id', $user->id)->first()->status))->toBe(MembershipStatus::Active);
    $this->assertAuthenticatedAs($user);
});

it('lets an existing person accept a new school invitation after signing in', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'busy.teacher@example.test']);
    joinSchool($user, $this->fixture['royal'], SchoolRole::Accountant);
    [, $token] = ($this->invite)('busy.teacher@example.test');

    $this->post("{$this->bright}/invitations/{$token}/accept")->assertRedirectContains('/login');

    $this->actingAs($user)->post("{$this->bright}/invitations/{$token}/accept")->assertRedirectContains('/school');

    expect(inSchool($this->fixture['bright'], fn () => $user->fresh()->getRoleNames()->all()))->toBe(['Teacher'])
        ->and(inSchool($this->fixture['royal'], fn () => $user->fresh()->getRoleNames()->all()))->toBe(['Accountant'])
        ->and(inPlatform(fn () => SchoolMembership::where('user_id', $user->id)->count()))->toBe(2);
});

it('rejects an expired invitation', function () {
    Notification::fake();
    [$invitation, $token] = ($this->invite)();
    $invitation->forceFill(['expires_at' => now()->subMinute()])->save();

    expect(fn () => inSchool($this->fixture['bright'], fn () => app(InvitationService::class)->accept($token, null, ['name' => 'X', 'password' => 'a-strong-password'])))
        ->toThrow(InvitationException::class, 'expired');

    $this->get("{$this->bright}/invitations/{$token}")->assertInertia(fn ($page) => $page->where('state', 'expired'));
});

it('rejects a revoked invitation', function () {
    Notification::fake();
    [$invitation, $token] = ($this->invite)();

    $this->actingAs($this->admin)->delete("{$this->bright}/school/invitations/{$invitation->public_id}")->assertRedirect();

    $this->post("{$this->bright}/invitations/{$token}/accept", ['name' => 'X', 'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password'])
        ->assertSessionHasErrors('invitation');
    expect(User::where('email', 'new.teacher@example.test')->exists())->toBeFalse();
});

it('cannot be used twice', function () {
    Notification::fake();
    [, $token] = ($this->invite)();
    $payload = ['name' => 'Ama Owusu', 'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password'];

    $this->post("{$this->bright}/invitations/{$token}/accept", $payload)->assertRedirectContains('/school');
    auth()->logout();

    $this->post("{$this->bright}/invitations/{$token}/accept", $payload)->assertSessionHasErrors('invitation');
    expect(User::where('email', 'new.teacher@example.test')->count())->toBe(1);
});

it('rejects someone signed in with a different email address', function () {
    Notification::fake();
    [, $token] = ($this->invite)('intended@example.test');
    $other = User::factory()->create(['email' => 'someone.else@example.test']);

    $this->actingAs($other)->post("{$this->bright}/invitations/{$token}/accept")->assertSessionHasErrors('invitation');

    expect(inPlatform(fn () => SchoolMembership::where('user_id', $other->id)->count()))->toBe(0);
});

it('does not create duplicate memberships', function () {
    Notification::fake();
    $member = User::factory()->create(['email' => 'already@example.test']);
    joinSchool($member, $this->fixture['bright'], SchoolRole::Teacher);

    expect(fn () => ($this->invite)('already@example.test'))->toThrow(InvitationException::class, 'already a member');
});

it('does not revive a suspended membership through a new invitation', function () {
    Notification::fake();
    $member = User::factory()->create(['email' => 'paused@example.test']);
    joinSchool($member, $this->fixture['bright'], SchoolRole::Teacher, MembershipStatus::Suspended);

    expect(fn () => ($this->invite)('paused@example.test'))->toThrow(InvitationException::class);
});

it('lets a revoked member return through a new invitation', function () {
    Notification::fake();
    $member = User::factory()->create(['email' => 'back@example.test']);
    joinSchool($member, $this->fixture['bright'], SchoolRole::Teacher, MembershipStatus::Revoked);
    [, $token] = ($this->invite)('back@example.test');

    $this->actingAs($member)->post("{$this->bright}/invitations/{$token}/accept")->assertRedirectContains('/school');

    expect(inSchool($this->fixture['bright'], fn () => SchoolMembership::where('user_id', $member->id)->first()->status))->toBe(MembershipStatus::Active)
        ->and(inPlatform(fn () => SchoolMembership::where('user_id', $member->id)->count()))->toBe(1);
});

it('refuses roles the inviter may not hand out', function () {
    Notification::fake();
    $foreign = schoolRoleModel($this->fixture['royal'], SchoolRole::Teacher);
    $accountant = schoolRoleModel($this->fixture['bright'], SchoolRole::Accountant);

    expect(fn () => ($this->invite)('x@example.test', $foreign))->toThrow(AuthorizationException::class)
        ->and(fn () => ($this->invite)('x@example.test', $accountant))->toThrow(AuthorizationException::class);
    $this->actingAs($this->admin)->post("{$this->bright}/school/invitations", ['email' => 'x@example.test', 'role_id' => $foreign->id])->assertNotFound();
});

it('rejects an invitation whose stored role was tampered with', function () {
    Notification::fake();
    [$invitation, $token] = ($this->invite)();
    $invitation->forceFill(['intended_role_id' => schoolRoleModel($this->fixture['royal'], SchoolRole::Proprietor)->id])->save();

    expect(fn () => inSchool($this->fixture['bright'], fn () => app(InvitationService::class)->accept($token, null, ['name' => 'X', 'password' => 'a-strong-password'])))
        ->toThrow(InvitationException::class);
    expect(User::where('email', 'new.teacher@example.test')->exists())->toBeFalse();
});

it('does not accept a school\'s token on another school\'s domain', function () {
    Notification::fake();
    [, $token] = ($this->invite)();

    $this->get("{$this->royal}/invitations/{$token}")->assertInertia(fn ($page) => $page->where('state', 'invalid'));
    $this->post("{$this->royal}/invitations/{$token}/accept", ['name' => 'X', 'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password'])
        ->assertSessionHasErrors('invitation');
});

it('replaces an earlier pending invitation for the same address', function () {
    Notification::fake();
    [$first] = ($this->invite)('same@example.test');
    [$second] = ($this->invite)('same@example.test');

    expect($first->fresh()->status)->toBe(InvitationStatus::Revoked)
        ->and($second->fresh()->status)->toBe(InvitationStatus::Pending);
});

it('shows an invalid page for unknown tokens', function () {
    $this->get("{$this->bright}/invitations/".str_repeat('a', 64))->assertOk()->assertInertia(fn ($page) => $page->where('state', 'invalid'));
});

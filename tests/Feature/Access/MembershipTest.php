<?php

use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Exceptions\Access\InvalidMembershipTransitionException;
use App\Models\Access\SchoolMembership;
use App\Models\Audit\SchoolAuditLog;
use App\Models\User;
use App\Services\Authorization\SchoolMembershipService;
use Illuminate\Database\UniqueConstraintViolationException;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->bright = 'http://brightfuture.platform.test';
    $this->royal = 'http://royalacademy.platform.test';
});

it('allows one person to belong to several schools with independent roles', function () {
    $user = User::factory()->create();
    joinSchool($user, $this->fixture['bright'], SchoolRole::Teacher);
    joinSchool($user, $this->fixture['royal'], SchoolRole::Accountant);

    expect(inSchool($this->fixture['bright'], fn () => $user->getRoleNames()->all()))->toBe(['Teacher'])
        ->and(inSchool($this->fixture['royal'], fn () => $user->getRoleNames()->all()))->toBe(['Accountant'])
        ->and(inPlatform(fn () => SchoolMembership::where('user_id', $user->id)->count()))->toBe(2);
});

it('prevents duplicate memberships for the same school', function () {
    $user = User::factory()->create();
    joinSchool($user, $this->fixture['bright']);

    joinSchool($user, $this->fixture['bright']);
})->throws(UniqueConstraintViolationException::class);

it('refuses to invite someone who is already an active member', function () {
    $user = User::factory()->create();
    joinSchool($user, $this->fixture['bright']);

    inSchool($this->fixture['bright'], fn () => app(SchoolMembershipService::class)->invite($user));
})->throws(InvalidMembershipTransitionException::class);

it('grants school access only to an active membership', function (MembershipStatus $status, int $expected) {
    $user = User::factory()->create();
    joinSchool($user, $this->fixture['bright'], SchoolRole::Headteacher, $status);

    $this->actingAs($user)->get("{$this->bright}/school")->assertStatus($expected);
})->with([
    'active' => [MembershipStatus::Active, 200],
    'invited' => [MembershipStatus::Invited, 403],
    'suspended' => [MembershipStatus::Suspended, 403],
    'revoked' => [MembershipStatus::Revoked, 403],
]);

it('denies a signed-in user who has no membership in the school', function () {
    $user = User::factory()->create();
    joinSchool($user, $this->fixture['royal'], SchoolRole::Headteacher);

    $this->actingAs($user)->get("{$this->bright}/school")->assertForbidden();
    $this->actingAs($user)->get("{$this->royal}/school")->assertOk();
});

it('evaluates a user in each school independently', function () {
    $user = User::factory()->create();
    joinSchool($user, $this->fixture['bright'], SchoolRole::Headteacher);
    joinSchool($user, $this->fixture['royal'], SchoolRole::Parent);

    $this->actingAs($user)->get("{$this->bright}/school")->assertOk();
    // Phase 12: a parent has no school dashboard; the school home sends them to their portal instead of a 403 page.
    $this->actingAs($user)->get("{$this->royal}/school")->assertRedirect("{$this->royal}/portal");
    $this->actingAs($user)->get("{$this->royal}/school/students")->assertForbidden();
    $this->actingAs($user)->get("{$this->royal}/portal")->assertOk();
});

it('denies school access when the global account is suspended', function () {
    $user = User::factory()->suspended()->create();
    joinSchool($user, $this->fixture['bright'], SchoolRole::Headteacher);

    $this->actingAs($user)->get("{$this->bright}/school")->assertRedirectContains('/login');
});

it('defines the allowed membership transitions', function (MembershipStatus $from, MembershipStatus $to, bool $allowed) {
    expect($from->canTransitionTo($to))->toBe($allowed);
})->with([
    [MembershipStatus::Invited, MembershipStatus::Active, true],
    [MembershipStatus::Invited, MembershipStatus::Suspended, false],
    [MembershipStatus::Active, MembershipStatus::Suspended, true],
    [MembershipStatus::Active, MembershipStatus::Invited, false],
    [MembershipStatus::Suspended, MembershipStatus::Active, true],
    [MembershipStatus::Revoked, MembershipStatus::Active, false],
    [MembershipStatus::Revoked, MembershipStatus::Invited, true],
]);

it('revokes a membership, removes the roles and keeps the history', function () {
    $admin = User::factory()->create();
    joinSchool($admin, $this->fixture['bright'], SchoolRole::SchoolAdministrator);
    $member = User::factory()->create();
    $membership = joinSchool($member, $this->fixture['bright'], SchoolRole::Teacher);

    $this->actingAs($admin)->post("{$this->bright}/school/members/{$membership->public_id}/revoke")->assertRedirect();

    $row = inPlatform(fn () => SchoolMembership::find($membership->id));
    expect($row->status)->toBe(MembershipStatus::Revoked)
        ->and($row->revoked_at)->not->toBeNull()
        ->and(inSchool($this->fixture['bright'], fn () => $member->fresh()->getRoleNames()->all()))->toBe([])
        ->and(inSchool($this->fixture['bright'], fn () => SchoolAuditLog::where('action', 'membership.revoked')->count()))->toBe(1);

    $this->actingAs($member)->get("{$this->bright}/portal")->assertForbidden();
});

it('suspends and reinstates a membership', function () {
    $admin = User::factory()->create();
    joinSchool($admin, $this->fixture['bright'], SchoolRole::SchoolAdministrator);
    $member = User::factory()->create();
    $membership = joinSchool($member, $this->fixture['bright'], SchoolRole::Teacher);

    $this->actingAs($admin)->post("{$this->bright}/school/members/{$membership->public_id}/suspend")->assertRedirect();
    $this->actingAs($member)->get("{$this->bright}/portal")->assertForbidden();

    $this->actingAs($admin)->post("{$this->bright}/school/members/{$membership->public_id}/reinstate")->assertRedirect();
    $this->actingAs($member)->get("{$this->bright}/portal")->assertOk();
});

it('stops members changing their own membership or one with more permissions', function () {
    $admin = User::factory()->create();
    $adminMembership = joinSchool($admin, $this->fixture['bright'], SchoolRole::SchoolAdministrator);
    $owner = User::factory()->create();
    $ownerMembership = joinSchool($owner, $this->fixture['bright'], SchoolRole::Proprietor);

    $this->actingAs($admin)->post("{$this->bright}/school/members/{$adminMembership->public_id}/suspend")->assertForbidden();
    $this->actingAs($admin)->post("{$this->bright}/school/members/{$ownerMembership->public_id}/suspend")->assertForbidden();
});

it('cannot reach another school\'s membership by its identifier', function () {
    $admin = User::factory()->create();
    joinSchool($admin, $this->fixture['bright'], SchoolRole::SchoolAdministrator);
    $other = User::factory()->create();
    $foreign = joinSchool($other, $this->fixture['royal'], SchoolRole::Teacher);

    $this->actingAs($admin)->post("{$this->bright}/school/members/{$foreign->public_id}/suspend")->assertNotFound();
});

it('lists only the schools where the user is an active member', function () {
    $user = User::factory()->create();
    joinSchool($user, $this->fixture['bright']);
    joinSchool($user, $this->fixture['royal'], SchoolRole::Teacher, MembershipStatus::Suspended);

    $schools = app(SchoolMembershipService::class)->schoolsFor($user);

    expect($schools->pluck('slug')->all())->toBe(['brightfuture']);
});

it('shows a school admin only that school\'s members', function () {
    $admin = User::factory()->create();
    joinSchool($admin, $this->fixture['bright'], SchoolRole::SchoolAdministrator);
    $outsider = User::factory()->create(['email' => 'outsider@example.test']);
    joinSchool($outsider, $this->fixture['royal']);

    $this->actingAs($admin)->get("{$this->bright}/school/access")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('school/access/index')->has('members', 1)->where('members.0.email', $admin->email));
});

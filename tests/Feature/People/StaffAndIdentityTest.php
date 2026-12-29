<?php

use App\Enums\MembershipStatus;
use App\Enums\People\EmploymentStatus;
use App\Enums\People\StaffCategory;
use App\Enums\SchoolRole;
use App\Models\Academic\TeachingAssignment;
use App\Models\Audit\SchoolAuditLog;
use App\Models\People\StaffIdentity;
use App\Models\People\StaffMember;
use App\Models\User;
use App\Notifications\People\StaffIdentityChanged;
use App\Notifications\SchoolInvitationNotification;
use App\Services\People\StaffIdentityService;
use App\Services\People\StaffService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->fixture = peopleSchools();
    $this->bright = $this->fixture['bright'];
    $this->royal = $this->fixture['royal'];
    $this->manager = schoolManager($this->bright);
});

it('gives every teacher a unique internal identity and numbers duplicate names', function () {
    $john = makeTeacher($this->bright, $this->manager);
    $second = makeTeacher($this->bright, $this->manager);
    $accented = makeTeacher($this->bright, $this->manager, 'Kwámè', 'Ásàntè-Bóateng');
    $cook = makeTeacher($this->bright, $this->manager, 'Ama', 'Serwaa', StaffCategory::NonTeaching);

    expect($john->staff_number)->toBe('STF0001')
        ->and($john->internal_identity)->toBe('john.mensah@brightfuture.school')
        ->and($second->internal_identity)->toBe('john.mensah2@brightfuture.school')
        ->and($accented->internal_identity)->toBe('kwame.asanteboateng@brightfuture.school')
        ->and($cook->internal_identity)->toBeNull()
        ->and($cook->staff_number)->toBe('STF0004');

    // Non-teaching staff get one only when asked.
    $this->actingAs($this->manager)->post(BRIGHT_SCHOOL.'/staff', ['first_name' => 'Kojo', 'last_name' => 'Badu', 'employment_type' => 'full_time', 'create_identity' => true])
        ->assertSessionHasNoErrors();
    expect(inSchool($this->bright, fn () => StaffMember::query()->where('first_name', 'Kojo')->sole()->internal_identity))->toBe('kojo.badu@brightfuture.school');

    // ... or later, on request, which is audited and happens only once.
    $this->post(BRIGHT_SCHOOL."/staff/{$cook->public_id}/identity/assign")->assertSessionHasNoErrors();
    $this->post(BRIGHT_SCHOOL."/staff/{$cook->public_id}/identity/assign")->assertSessionHasErrors(['identity' => 'This person already has an internal identity.']);
    expect(inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'staff.identity_assigned')->sole()->metadata))
        ->toBe(['identity' => 'ama.serwaa@brightfuture.school']);

    // Another school's John Mensah gets its own namespace, and no identity can ever exist twice on the platform.
    $royalJohn = makeTeacher($this->royal, schoolManager($this->royal));
    expect($royalJohn->internal_identity)->toBe('john.mensah@royalacademy.school');
    expect(fn () => inSchool($this->royal, fn () => (new StaffIdentity)->forceFill([
        'staff_member_id' => $royalJohn->id, 'identity' => 'john.mensah@brightfuture.school', 'status' => StaffIdentity::ACTIVE, 'assigned_at' => now(),
    ])->save()))->toThrow(UniqueConstraintViolationException::class);

    // The URL segment decides the category: a teacher is not reachable as non-teaching staff.
    $this->get(BRIGHT_SCHOOL."/staff/{$john->public_id}")->assertNotFound();
    $this->get(BRIGHT_SCHOOL."/teachers/{$john->public_id}")->assertOk();
});

it('lets a school choose its own identity namespace, but never one that belongs to another school', function () {
    $royalManager = schoolManager($this->royal);
    makeTeacher($this->bright, $this->manager);

    expect(fn () => peopleSettings($this->royal, $royalManager, ['identity_domain' => 'brightfuture.school']))
        ->toThrow(ValidationException::class, 'This namespace belongs to another school.');

    peopleSettings($this->bright, $this->manager, ['identity_domain' => 'BrightFutureAcademy.school']);
    expect(makeTeacher($this->bright, $this->manager, 'Esi', 'Mensah')->internal_identity)->toBe('esi.mensah@brightfutureacademy.school');

    expect(fn () => peopleSettings($this->royal, $royalManager, ['identity_domain' => 'brightfutureacademy.school']))->toThrow(ValidationException::class)
        ->and(fn () => peopleSettings($this->royal, $royalManager, ['identity_domain' => 'not a domain']))->toThrow(ValidationException::class);

    // The default namespace keeps the school address whole, so "royal-academy" and "royalacademy" never share one.
    inPlatform(fn () => $this->royal->forceFill(['slug' => 'royal-academy'])->save());
    expect(makeTeacher($this->royal, $royalManager, 'Yaw')->internal_identity)->toBe('yaw.mensah@royal-academy.school');

    peopleSettings($this->royal, $royalManager, ['identity_domain' => 'royal.edu.gh']);
    expect(makeTeacher($this->royal, $royalManager)->internal_identity)->toBe('john.mensah@royal.edu.gh');

    // Bright's existing identities are unchanged by the new namespace.
    expect(inSchool($this->bright, fn () => StaffMember::query()->where('first_name', 'John')->sole()->internal_identity))->toBe('john.mensah@brightfuture.school');
});

it('regenerates an identity only with permission, retires the old one for good, audits it and tells the person', function () {
    Notification::fake();
    $teacher = makeTeacher($this->bright, $this->manager);
    $assistant = schoolManager($this->bright, SchoolRole::AssistantHeadteacher);
    $account = User::factory()->create();
    joinSchool($account, $this->bright, SchoolRole::Teacher);
    inSchool($this->bright, fn () => $teacher->forceFill(['user_id' => $account->id])->save());

    $this->actingAs($assistant)->post(BRIGHT_SCHOOL."/teachers/{$teacher->public_id}/identity", ['reason' => 'Name corrected'])->assertForbidden();
    expect(fn () => inSchool($this->bright, fn () => app(StaffIdentityService::class)->regenerate($assistant, $teacher, 'Name corrected')))
        ->toThrow(AuthorizationException::class);

    $this->actingAs($this->manager)->post(BRIGHT_SCHOOL."/teachers/{$teacher->public_id}/identity", ['reason' => 'x'])->assertSessionHasErrors('reason');
    $this->post(BRIGHT_SCHOOL."/teachers/{$teacher->public_id}/identity", ['reason' => 'Name corrected'])->assertSessionHasNoErrors();

    $identities = inSchool($this->bright, fn () => StaffIdentity::query()->where('staff_member_id', $teacher->id)->orderBy('id')->get());
    expect($identities->pluck('identity')->all())->toBe(['john.mensah@brightfuture.school', 'john.mensah2@brightfuture.school'])
        ->and($identities->pluck('status')->all())->toBe([StaffIdentity::RETIRED, StaffIdentity::ACTIVE])
        ->and(inSchool($this->bright, fn () => $teacher->fresh()->internal_identity))->toBe('john.mensah2@brightfuture.school');

    $log = inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'staff.identity_regenerated')->sole());
    expect($log->metadata)->toMatchArray(['from' => 'john.mensah@brightfuture.school', 'to' => 'john.mensah2@brightfuture.school', 'reason' => 'Name corrected'])
        ->and($log->user_id)->toBe($this->manager->id);
    Notification::assertSentTo($account, StaffIdentityChanged::class);

    // A retired identity is never handed out again, even to someone with the same name.
    expect(makeTeacher($this->bright, $this->manager)->internal_identity)->toBe('john.mensah3@brightfuture.school');
});

it('invites a teacher through the existing invitation flow, explains the identity and links the account on acceptance', function () {
    Notification::fake();
    $teacher = makeTeacher($this->bright, $this->manager);
    $role = schoolRoleModel($this->bright, SchoolRole::Teacher);

    $this->actingAs($this->manager)->post(BRIGHT_SCHOOL."/teachers/{$teacher->public_id}/invite", ['email' => 'John.Real@example.test', 'role_id' => $role->id])
        ->assertSessionHasNoErrors();

    $sent = null;
    Notification::assertSentOnDemand(SchoolInvitationNotification::class, function (SchoolInvitationNotification $n, array $channels, AnonymousNotifiable $notifiable) use (&$sent) {
        $sent = $n;

        return strtolower($notifiable->routes['mail']) === 'john.real@example.test';
    });
    expect($sent->details)->toBe(StaffIdentityService::explanation('john.mensah@brightfuture.school'))
        ->and($sent->details[1])->toContain('It is not an email address');

    // The invited person accepts as a guest and creates their account.
    app('auth')->forgetGuards();
    $this->post($sent->url.'/accept', ['name' => 'John Mensah', 'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password'])
        ->assertSessionHasNoErrors();

    $user = User::query()->where('email', 'john.real@example.test')->sole();
    expect(inSchool($this->bright, fn () => $teacher->fresh()->user_id))->toBe($user->id)
        ->and(inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'staff.account_linked')->exists()))->toBeTrue()
        ->and(User::query()->where('email', 'like', '%@brightfuture.school')->exists())->toBeFalse();

    $this->actingAs($this->manager)->post(BRIGHT_SCHOOL."/teachers/{$teacher->public_id}/invite", ['email' => 'other@example.test', 'role_id' => $role->id])
        ->assertSessionHasErrors(['email' => 'This staff member already has an account.']);
});

it('changes employment status without touching the account unless asked', function () {
    $teacher = makeTeacher($this->bright, $this->manager);
    $account = User::factory()->create();
    $membership = joinSchool($account, $this->bright, SchoolRole::Teacher);
    inSchool($this->bright, fn () => $teacher->forceFill(['user_id' => $account->id])->save());
    $this->actingAs($this->manager);
    $url = BRIGHT_SCHOOL."/teachers/{$teacher->public_id}/employment";

    $this->post($url, ['employment_status' => 'on_leave', 'reason' => 'Maternity leave'])->assertSessionHasNoErrors();
    expect(inPlatform(fn () => $membership->fresh()->status))->toBe(MembershipStatus::Active);

    $this->post($url, ['employment_status' => 'on_leave', 'reason' => 'Again'])->assertSessionHasErrors(['employment_status' => 'The staff member already has this status.']);

    // Suspending the account as well needs users.manage.
    $officer = schoolManager($this->bright, SchoolRole::SchoolAdministrator);
    inSchool($this->bright, fn () => app(StaffService::class)->changeEmployment($officer, $teacher->fresh(), EmploymentStatus::Suspended, 'Investigation', suspendAccount: true));
    expect(inPlatform(fn () => $membership->fresh()->status))->toBe(MembershipStatus::Suspended)
        ->and(inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'staff.employment_status_changed')->latest('id')->first()->metadata))
        ->toMatchArray(['from' => 'on_leave', 'to' => 'suspended', 'account_suspended' => true]);

    $accountant = schoolManager($this->bright, SchoolRole::Accountant);
    $this->actingAs($accountant)->post($url, ['employment_status' => 'active', 'reason' => 'Back'])->assertForbidden();
});

it('keeps staff who still teach, and retires the identity when a record is deleted', function () {
    $teacher = makeTeacher($this->bright, $this->manager);
    $class = makeClass($this->bright);
    inSchool($this->bright, fn () => app(StaffService::class)->assignTeaching($this->manager, $teacher, $class, null));
    $this->actingAs($this->manager);

    $this->delete(BRIGHT_SCHOOL."/teachers/{$teacher->public_id}", ['reason' => 'Left the school'])
        ->assertSessionHasErrors(['staff' => 'Reassign this person\'s classes and subjects before deleting the record.']);

    $assignment = inSchool($this->bright, fn () => TeachingAssignment::query()->sole());
    $this->delete(BRIGHT_SCHOOL."/teachers/{$teacher->public_id}/assignments/{$assignment->id}")->assertSessionHasNoErrors();
    $this->delete(BRIGHT_SCHOOL."/teachers/{$teacher->public_id}", ['reason' => 'Left the school'])->assertRedirect('/school/teachers');

    expect(inSchool($this->bright, fn () => StaffIdentity::query()->sole()->status))->toBe(StaffIdentity::RETIRED)
        ->and(inSchool($this->bright, fn () => StaffMember::withTrashed()->find($teacher->id)->trashed()))->toBeTrue()
        ->and(makeTeacher($this->bright, $this->manager)->internal_identity)->toBe('john.mensah2@brightfuture.school');

    // Another school's teacher cannot be changed through this school's URLs.
    $royalTeacher = makeTeacher($this->royal, schoolManager($this->royal), 'Yaw');
    $this->post(BRIGHT_SCHOOL."/teachers/{$royalTeacher->public_id}/employment", ['employment_status' => 'resigned', 'reason' => 'Left'])->assertNotFound();
    $this->post(BRIGHT_SCHOOL."/teachers/{$royalTeacher->public_id}/identity", ['reason' => 'Name corrected'])->assertNotFound();
});

it('accepts the staff form as the browser sends it, with the staff number blank, typed or changed', function () {
    $this->actingAs($this->manager);
    // The form always sends staff_number, empty when left blank (the controller turns '' into null).
    $form = ['staff_number' => '', 'first_name' => 'Efua', 'middle_name' => '', 'last_name' => 'Owusu', 'employment_type' => 'full_time', 'phone' => '', 'email' => ''];

    // Blank: the next number is generated.
    $this->post(BRIGHT_SCHOOL.'/teachers', $form)->assertSessionHasNoErrors()->assertRedirect();
    $efua = inSchool($this->bright, fn () => StaffMember::query()->where('first_name', 'Efua')->sole());
    expect($efua->staff_number)->toBe('STF0001');

    // Typed: checked, then kept in capitals.
    $this->post(BRIGHT_SCHOOL.'/staff', ['staff_number' => 'gh/2024-17', 'first_name' => 'Kwesi'] + $form)->assertSessionHasNoErrors()->assertRedirect();
    expect(inSchool($this->bright, fn () => StaffMember::query()->where('first_name', 'Kwesi')->sole()->staff_number))->toBe('GH/2024-17');

    // A bad format or a number already used in the school is refused, and nothing is created.
    $this->post(BRIGHT_SCHOOL.'/staff', ['staff_number' => 'no spaces', 'first_name' => 'Abena'] + $form)->assertSessionHasErrors('staff_number');
    $this->post(BRIGHT_SCHOOL.'/staff', ['staff_number' => 'GH/2024-17', 'first_name' => 'Abena'] + $form)
        ->assertSessionHasErrors(['staff_number' => 'This staff ID is already used in your school.']);
    expect(inSchool($this->bright, fn () => StaffMember::query()->where('first_name', 'Abena')->exists()))->toBeFalse();

    // Editing: the unchanged number goes through; a changed one is checked before it is saved.
    $edit = fn (array $changes) => $this->put(BRIGHT_SCHOOL."/teachers/{$efua->public_id}", $changes + ['staff_number' => $efua->staff_number] + $form);
    $saved = fn () => inSchool($this->bright, fn () => $efua->fresh()->only(['staff_number', 'last_name']));
    $edit(['last_name' => 'Owusu-Ansah'])->assertSessionHasNoErrors()->assertRedirect();
    expect($saved())->toBe(['staff_number' => 'STF0001', 'last_name' => 'Owusu-Ansah']);

    // A refused number leaves the whole record as it was.
    $edit(['staff_number' => 'GH/2024-17', 'last_name' => 'Changed'])->assertSessionHasErrors(['staff_number' => 'This staff ID is already used in your school.']);
    expect($saved())->toBe(['staff_number' => 'STF0001', 'last_name' => 'Owusu-Ansah']);

    $edit(['staff_number' => 'stf0099', 'last_name' => 'Owusu-Ansah'])->assertSessionHasNoErrors()->assertRedirect();
    expect($saved())->toBe(['staff_number' => 'STF0099', 'last_name' => 'Owusu-Ansah']);
});

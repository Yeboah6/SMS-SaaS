<?php

use App\Models\Access\SchoolMembership;
use App\Models\Audit\SchoolAuditLog;
use App\Models\People\Guardian;
use App\Models\People\GuardianStudent;
use App\Models\User;
use App\Services\People\GuardianService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->fixture = peopleSchools(royalSubscribed: true);
    $this->bright = $this->fixture['bright'];
    $this->royal = $this->fixture['royal'];
    $this->manager = schoolManager($this->bright);
    $this->student = makeApplicant($this->bright, $this->manager);
});

function makeGuardian($school, User $actor, array $data = []): Guardian
{
    return inSchool($school, fn () => app(GuardianService::class)->create($actor, $data + ['first_name' => 'Kwabena', 'last_name' => 'Owusu', 'phone' => '0201112222']));
}

it('links parents to several students with relationship flags and exactly one primary contact', function () {
    $sibling = makeApplicant($this->bright, $this->manager, ['first_name' => 'Kwame']);
    $this->actingAs($this->manager);

    // A new parent is created and linked in one step; the student's first parent becomes the primary contact.
    $this->post(BRIGHT_SCHOOL."/students/{$this->student->public_id}/guardians", [
        'guardian' => ['first_name' => 'Akosua', 'last_name' => 'Owusu', 'phone' => '024 123 4567', 'email' => 'Akosua@Example.test'],
        'relationship' => 'mother',
        'can_pickup' => true,
    ])->assertSessionHasNoErrors();
    $mother = inSchool($this->bright, fn () => Guardian::query()->sole());
    expect($mother->phone)->toBe('0241234567')->and($mother->email)->toBe('akosua@example.test');

    $father = makeGuardian($this->bright, $this->manager);
    $this->post(BRIGHT_SCHOOL."/students/{$this->student->public_id}/guardians", ['guardian_id' => $father->public_id, 'relationship' => 'father', 'is_primary' => true, 'receives_financial' => true])
        ->assertSessionHasNoErrors();
    $this->post(BRIGHT_SCHOOL."/students/{$sibling->public_id}/guardians", ['guardian_id' => $mother->public_id, 'relationship' => 'mother'])->assertSessionHasNoErrors();

    $links = inSchool($this->bright, fn () => GuardianStudent::query()->where('student_id', $this->student->id)->get()->keyBy('relationship'));
    expect($links['father']->is_primary)->toBeTrue()
        ->and($links['father']->receives_financial)->toBeTrue()
        ->and($links['mother']->is_primary)->toBeFalse()
        ->and($links['mother']->can_pickup)->toBeTrue()
        ->and(inSchool($this->bright, fn () => GuardianStudent::query()->where('guardian_id', $mother->id)->count()))->toBe(2);

    // The database refuses a second primary contact for the same student.
    expect(fn () => inSchool($this->bright, fn () => $links['mother']->forceFill(['is_primary' => true])->save()))
        ->toThrow(UniqueConstraintViolationException::class);

    // Editing a link updates it in place.
    $this->put(BRIGHT_SCHOOL."/students/{$this->student->public_id}/guardians/{$mother->public_id}", ['relationship' => 'mother', 'is_primary' => true, 'is_emergency_contact' => true])
        ->assertSessionHasNoErrors();
    $primary = inSchool($this->bright, fn () => GuardianStudent::query()->where('student_id', $this->student->id)->where('is_primary', true)->sole());
    expect($primary->guardian_id)->toBe($mother->id)->and($primary->is_emergency_contact)->toBeTrue();
});

it('accepts the built-in relationship types and the school\'s own, and nothing else', function () {
    $guardian = makeGuardian($this->bright, $this->manager);
    $this->actingAs($this->manager);
    $link = fn (string $relationship) => $this->post(BRIGHT_SCHOOL."/students/{$this->student->public_id}/guardians", ['guardian_id' => $guardian->public_id, 'relationship' => $relationship]);

    $link('uncle')->assertSessionHasErrors(['relationship' => "Choose one of the school's relationship types."]);

    peopleSettings($this->bright, $this->manager, ['relationship_types' => ['uncle', 'foster parent']]);
    $link('uncle')->assertSessionHasNoErrors();
    $link('grandparent')->assertSessionHasNoErrors();

    expect(inSchool($this->bright, fn () => GuardianStudent::query()->sole()->relationship))->toBe('grandparent');
    expect(fn () => peopleSettings($this->bright, $this->manager, ['relationship_types' => ['father']]))->toThrow(ValidationException::class);
});

it('never creates or attaches a login account for a parent', function () {
    $existing = User::factory()->create(['email' => 'akosua@example.test']);
    $users = User::query()->count();
    $memberships = inPlatform(fn () => SchoolMembership::query()->count());

    $this->actingAs($this->manager)->post(BRIGHT_SCHOOL."/students/{$this->student->public_id}/guardians", [
        'guardian' => ['first_name' => 'Akosua', 'last_name' => 'Owusu', 'phone' => '0241234567', 'email' => 'akosua@example.test'],
        'relationship' => 'mother',
    ])->assertSessionHasNoErrors();

    expect(User::query()->count())->toBe($users)
        ->and(inPlatform(fn () => SchoolMembership::query()->count()))->toBe($memberships)
        ->and(inSchool($this->bright, fn () => Guardian::query()->sole()->user_id))->toBeNull()
        ->and(inPlatform(fn () => SchoolMembership::query()->where('user_id', $existing->id)->exists()))->toBeFalse();
});

it('warns about a parent who already exists, and lets staff confirm a different person', function () {
    makeGuardian($this->bright, $this->manager, ['first_name' => 'Akosua', 'phone' => '0241234567', 'email' => 'akosua@example.test']);
    $this->actingAs($this->manager);

    $this->post(BRIGHT_SCHOOL.'/parents', ['first_name' => 'Ama', 'last_name' => 'Mensah', 'phone' => '024-123-4567'])->assertSessionHasErrors('phone');
    $this->post(BRIGHT_SCHOOL.'/parents', ['first_name' => 'Ama', 'last_name' => 'Mensah', 'phone' => '0550000000', 'email' => 'AKOSUA@example.test'])->assertSessionHasErrors('phone');
    $this->post(BRIGHT_SCHOOL.'/parents', ['first_name' => 'Ama', 'last_name' => 'Mensah', 'phone' => '024-123-4567', 'confirm_duplicate' => true])->assertSessionHasNoErrors();

    // Another school's parent with the same phone is not a duplicate, and never appears in this school's lookup.
    makeGuardian($this->royal, schoolManager($this->royal), ['first_name' => 'Yaa', 'last_name' => 'Boakye', 'phone' => '0209998888']);
    $this->post(BRIGHT_SCHOOL.'/parents', ['first_name' => 'Yaa', 'last_name' => 'Asare', 'phone' => '0209998888'])->assertSessionHasNoErrors();
    $this->getJson(BRIGHT_SCHOOL.'/parents/lookup?q=Boakye')->assertOk()->assertJsonCount(0, 'results');
    $this->getJson(BRIGHT_SCHOOL.'/parents/lookup?q=Akosua')->assertOk()->assertJsonCount(1, 'results');
});

it('keeps parents who are linked, and hides other schools\' parents', function () {
    $guardian = makeGuardian($this->bright, $this->manager);
    $royalGuardian = makeGuardian($this->royal, schoolManager($this->royal), ['first_name' => 'Yaa']);
    inSchool($this->bright, fn () => app(GuardianService::class)->link($this->manager, $this->student, $guardian, ['relationship' => 'father']));
    $this->actingAs($this->manager);

    $this->delete(BRIGHT_SCHOOL."/parents/{$guardian->public_id}")
        ->assertSessionHasErrors(['guardian' => 'Remove this parent from their students before deleting the record.']);

    $this->get(BRIGHT_SCHOOL."/parents/{$royalGuardian->public_id}")->assertNotFound();
    $this->put(BRIGHT_SCHOOL."/parents/{$royalGuardian->public_id}", ['first_name' => 'X', 'last_name' => 'Y', 'phone' => '0200000000'])->assertNotFound();
    $this->post(BRIGHT_SCHOOL."/students/{$this->student->public_id}/guardians", ['guardian_id' => $royalGuardian->public_id, 'relationship' => 'father'])->assertNotFound();

    $this->delete(BRIGHT_SCHOOL."/students/{$this->student->public_id}/guardians/{$guardian->public_id}")->assertSessionHasNoErrors();
    $this->delete(BRIGHT_SCHOOL."/parents/{$guardian->public_id}")->assertRedirect('/school/parents');

    expect(inSchool($this->bright, fn () => Guardian::withTrashed()->find($guardian->id)->trashed()))->toBeTrue()
        ->and(inSchool($this->bright, fn () => SchoolAuditLog::query()->whereIn('action', ['parents.created', 'parents.linked', 'parents.unlinked', 'parents.deleted'])->count()))->toBe(4);

    // Teachers can see students but cannot manage their parents. Phase 12: a teacher of the student's class (a teacher of
    // no class does not reach the student at all, so would get 404 before the permission check).
    $this->actingAs(teacherOf($this->bright, $this->manager, $this->student))
        ->post(BRIGHT_SCHOOL."/students/{$this->student->public_id}/guardians", ['guardian_id' => $guardian->public_id, 'relationship' => 'father'])->assertForbidden();
});

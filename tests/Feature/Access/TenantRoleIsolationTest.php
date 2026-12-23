<?php

use App\Enums\MembershipStatus;
use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Jobs\Concerns\TenantAware;
use App\Models\Platform\School;
use App\Models\User;
use App\Services\Authorization\InvitationService;
use App\Services\Authorization\PlatformAccess;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/*
 * Phase 9.2: one User object must never carry the roles or permissions of one school into another school or onto
 * the platform (or the other way round): within a request, across requests, or in queued jobs.
 */

class RoleProbeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, TenantAware;

    /** @var array<int, array{team: int|string|null, roles: array<int, string>, manageUsers: bool}> */
    public static array $seen = [];

    public function __construct(public int $userId)
    {
        $this->captureSchoolContext();
    }

    public function handle(): void
    {
        $user = User::query()->findOrFail($this->userId);

        self::$seen[] = ['team' => getPermissionsTeamId(), 'roles' => $user->getRoleNames()->all(), 'manageUsers' => $user->can('users.manage')];
    }
}

/** What the user can do in a school, always read through the same User object. */
function schoolAbilities(User $user, School $school): array
{
    return inSchool($school, fn () => [
        'roles' => $user->getRoleNames()->all(),
        'manageUsers' => $user->can('users.manage'),
        'createStudents' => $user->can('students.create'),
        'viewStudents' => $user->can('students.view'),
    ]);
}

beforeEach(function () {
    ['bright' => $this->a, 'royal' => $this->b] = twoSchools();
    $this->hostA = 'http://brightfuture.platform.test';
    $this->hostB = 'http://royalacademy.platform.test';
    $this->administrator = ['roles' => [SchoolRole::SchoolAdministrator->value], 'manageUsers' => true, 'createStudents' => true, 'viewStudents' => true];
    $this->subjectTeacher = ['roles' => [SchoolRole::SubjectTeacher->value], 'manageUsers' => false, 'createStudents' => false, 'viewStudents' => true];
    $this->nothing = ['roles' => [], 'manageUsers' => false, 'createStudents' => false, 'viewStudents' => false];
    RoleProbeJob::$seen = [];
});

describe('same user, different schools', function () {
    it('gives the same user object only the roles of the school it is working in', function () {
        $user = User::factory()->create();
        joinSchool($user, $this->a, SchoolRole::SchoolAdministrator);
        joinSchool($user, $this->b, SchoolRole::SubjectTeacher);

        expect(schoolAbilities($user, $this->a))->toBe($this->administrator)
            ->and(schoolAbilities($user, $this->b))->toBe($this->subjectTeacher);
    });

    it('restores the right roles when switching back and forth, and after a nested switch', function () {
        $user = User::factory()->create();
        joinSchool($user, $this->a, SchoolRole::SchoolAdministrator);
        joinSchool($user, $this->b, SchoolRole::SubjectTeacher);

        foreach ([$this->b, $this->a, $this->b, $this->a, $this->a, $this->b] as $school) {
            expect(schoolAbilities($user, $school))->toBe($school->is($this->a) ? $this->administrator : $this->subjectTeacher);
        }

        $nested = inSchool($this->a, fn () => [
            $user->can('users.manage'),
            inSchool($this->b, fn () => $user->can('users.manage')),
            $user->can('users.manage'),
        ]);

        expect($nested)->toBe([true, false, true]);
    });

    it('uses roles loaded for the current school without reading them again', function () {
        $user = User::factory()->create();
        joinSchool($user, $this->a, SchoolRole::Accountant);

        inSchool($this->a, function () use ($user) {
            $loaded = User::query()->with('roles')->findOrFail($user->id);
            DB::flushQueryLog();
            DB::enableQueryLog();

            expect($loaded->getRoleNames()->all())->toBe([SchoolRole::Accountant->value])->and(DB::getQueryLog())->toBe([]);
        });
    });
});

describe('no membership', function () {
    it('grants nothing in a school where the user has no membership, whatever they hold elsewhere', function () {
        $user = User::factory()->create();
        joinSchool($user, $this->a, SchoolRole::SchoolAdministrator);

        expect(schoolAbilities($user, $this->a))->toBe($this->administrator)
            ->and(schoolAbilities($user, $this->b))->toBe($this->nothing);

        $this->actingAs($user)->get("{$this->hostA}/school/students")->assertOk();
        $this->get("{$this->hostB}/school/students")->assertForbidden();
        $this->get("{$this->hostB}/school")->assertForbidden();
    });

    it('grants nothing through roles kept on a suspended membership', function () {
        $user = User::factory()->create();
        joinSchool($user, $this->a, SchoolRole::SchoolAdministrator);
        joinSchool($user, $this->b, SchoolRole::Headteacher, MembershipStatus::Suspended);

        expect(schoolAbilities($user, $this->a)['manageUsers'])->toBeTrue()
            ->and(schoolAbilities($user, $this->b))->toMatchArray(['manageUsers' => false, 'createStudents' => false, 'viewStudents' => false]);

        $this->actingAs($user)->get("{$this->hostB}/school/students")->assertForbidden();
    });
});

describe('platform and school separation', function () {
    it('keeps platform roles and school roles apart in both directions', function () {
        $user = makePlatformUser(PlatformRole::SuperAdmin);
        joinSchool($user, $this->a, SchoolRole::SubjectTeacher);
        $onPlatform = fn () => inPlatform(fn () => [
            'roles' => $user->getRoleNames()->all(),
            'viewSchools' => $user->can('platform.schools.view'),
            'viewStudents' => $user->can('students.view'),
        ]);
        $platformAbilities = ['roles' => [PlatformRole::SuperAdmin->value], 'viewSchools' => true, 'viewStudents' => false];

        expect($onPlatform())->toBe($platformAbilities)
            ->and(schoolAbilities($user, $this->a))->toBe($this->subjectTeacher)
            ->and(inSchool($this->a, fn () => $user->can('platform.schools.view')))->toBeFalse()
            ->and($onPlatform())->toBe($platformAbilities)
            // A platform check made inside a school leaves that school's roles in place.
            ->and(inSchool($this->a, fn () => [app(PlatformAccess::class)->hasAnyPlatformPermission($user), $user->getRoleNames()->all(), $user->can('users.manage')]))
            ->toBe([true, [SchoolRole::SubjectTeacher->value], false])
            // Platform authority gives nothing in a school the user does not belong to.
            ->and(schoolAbilities($user, $this->b))->toBe($this->nothing);
    });

    it('never lets a school role open the platform', function () {
        $user = User::factory()->create();
        joinSchool($user, $this->a, SchoolRole::Proprietor);

        expect(inSchool($this->a, fn () => app(PlatformAccess::class)->hasAnyPlatformPermission($user)))->toBeFalse()
            ->and(inPlatform(fn () => $user->getRoleNames()->all()))->toBe([])
            ->and(inSchool($this->a, fn () => $user->can('users.manage')))->toBeTrue();

        $this->actingAs($user)->get("{$this->hostA}/school/students")->assertOk();
        $this->get('http://admin.platform.test/platform')->assertForbidden();
    });
});

describe('process and context cleanup', function () {
    it('leaves no school or permission team behind after a request', function () {
        $user = User::factory()->create();
        joinSchool($user, $this->a, SchoolRole::SchoolAdministrator);

        $this->actingAs($user)->get("{$this->hostA}/school/students")->assertOk();

        expect(app(SchoolContext::class)->isUnset())->toBeTrue()->and(getPermissionsTeamId())->toBeNull();
    });

    it('serves sequential requests for different schools to the same signed-in user object', function () {
        $user = User::factory()->create();
        joinSchool($user, $this->a, SchoolRole::SchoolAdministrator);
        joinSchool($user, $this->b, SchoolRole::SubjectTeacher);
        $this->actingAs($user);

        foreach (range(1, 2) as $round) {
            $this->get("{$this->hostA}/school/access")->assertOk();
            $this->get("{$this->hostB}/school/access")->assertForbidden();
            $this->get("{$this->hostB}/school/students")->assertOk();
            $this->get("{$this->hostA}/school/students/create")->assertOk();
            $this->get("{$this->hostB}/school/students/create")->assertForbidden();
        }
    });

    it('runs each queued job with the roles of the school it was dispatched from, then cleans up', function () {
        $user = User::factory()->create();
        joinSchool($user, $this->a, SchoolRole::SchoolAdministrator);
        joinSchool($user, $this->b, SchoolRole::SubjectTeacher);

        inSchool($this->a, function () use ($user): void {
            RoleProbeJob::dispatch($user->id);
        });
        $afterFirst = [app(SchoolContext::class)->isUnset(), getPermissionsTeamId()];
        inSchool($this->b, function () use ($user): void {
            RoleProbeJob::dispatch($user->id);
        });

        expect(RoleProbeJob::$seen)->toBe([
            ['team' => $this->a->id, 'roles' => [SchoolRole::SchoolAdministrator->value], 'manageUsers' => true],
            ['team' => $this->b->id, 'roles' => [SchoolRole::SubjectTeacher->value], 'manageUsers' => false],
        ])->and($afterFirst)->toBe([true, null])
            ->and(app(SchoolContext::class)->isUnset())->toBeTrue()
            ->and(getPermissionsTeamId())->toBeNull();
    });

    it('starts the next job or request with no permission team, even if a context was left behind', function () {
        $user = User::factory()->create();
        joinSchool($user, $this->a, SchoolRole::SchoolAdministrator);

        app(SchoolContext::class)->set($this->a); // never cleaned up
        expect(getPermissionsTeamId())->toBe($this->a->id);

        app()->forgetScopedInstances(); // what the queue worker does after every job

        expect(app(SchoolContext::class)->isUnset())->toBeTrue()
            ->and(getPermissionsTeamId())->toBeNull()
            ->and(User::query()->findOrFail($user->id)->getRoleNames()->all())->toBe([]);
    });
});

describe('existing authorization behaviour', function () {
    it('gives an administrator of one school only the invited role when they accept an invitation to another', function () {
        Notification::fake();
        $user = User::factory()->create(['email' => 'head@example.test']);
        joinSchool($user, $this->a, SchoolRole::SchoolAdministrator);
        $inviter = User::factory()->create();
        joinSchool($inviter, $this->b, SchoolRole::SchoolAdministrator);
        [, $token] = inSchool($this->b, fn () => app(InvitationService::class)->create($inviter, 'head@example.test', schoolRoleModel($this->b, SchoolRole::SubjectTeacher), $this->hostB));

        $this->actingAs($user)->get("{$this->hostA}/school/access")->assertOk();
        $this->post("{$this->hostB}/invitations/{$token}/accept")->assertSessionHasNoErrors()->assertRedirect('/school');

        expect(schoolAbilities($user, $this->b))->toBe($this->subjectTeacher)
            ->and(schoolAbilities($user, $this->a))->toBe($this->administrator);
        $this->get("{$this->hostB}/school/access")->assertForbidden();
        $this->get("{$this->hostB}/school/students")->assertOk();
        $this->get("{$this->hostA}/school/access")->assertOk();
    });
});

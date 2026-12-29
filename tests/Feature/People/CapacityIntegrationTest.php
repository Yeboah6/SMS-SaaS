<?php

use App\Contracts\Subscriptions\ActiveEnrolmentCounter;
use App\Enums\People\EnrolmentStatus;
use App\Enums\People\StudentStatus;
use App\Enums\PlatformRole;
use App\Models\People\DataImport;
use App\Models\People\Student;
use App\Models\People\StudentEnrolment;
use App\Models\Subscriptions\SubscriptionEvent;
use App\Services\Students\ActiveStudentCounter;
use App\Services\Students\EnrolmentService;
use App\Services\Students\StudentStatusService;
use App\Services\Subscriptions\CapacityService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->fixture = peopleSchools(capacity: 3);
    $this->bright = $this->fixture['bright'];
    $this->royal = $this->fixture['royal'];
    $this->year = $this->fixture['brightYear'];
    $this->manager = schoolManager($this->bright);
    $this->class = makeClass($this->bright);
});

function activeStudents($school): ?int
{
    return inPlatform(fn () => app(CapacityService::class)->activeCount($school));
}

it('replaces the Phase 6 placeholder with a real count of active students', function () {
    expect(app(ActiveEnrolmentCounter::class))->toBeInstanceOf(ActiveStudentCounter::class)
        ->and(activeStudents($this->bright))->toBe(0);

    makeApplicant($this->bright, $this->manager);
    expect(activeStudents($this->bright))->toBe(0);

    admitStudent($this->bright, $this->manager, $this->class, $this->year);
    admitStudent($this->bright, $this->manager, $this->class, $this->year, ['first_name' => 'Esi']);
    expect(activeStudents($this->bright))->toBe(2)
        ->and(inPlatform(fn () => app(CapacityService::class)->summary($this->bright)))
        ->toMatchArray(['permitted' => 3, 'active' => 2, 'remaining' => 1, 'countAvailable' => true]);

    // Another school's students never count.
    activeSubscription($this->royal);
    setCapacity($this->royal, 10);
    admitStudent($this->royal, schoolManager($this->royal), makeClass($this->royal), $this->fixture['royalYear']);
    expect(activeStudents($this->bright))->toBe(2)
        ->and(activeStudents($this->royal))->toBe(1);
});

it('counts suspended students, frees the place when a student leaves and counts them again on re-enrolment', function () {
    $student = admitStudent($this->bright, $this->manager, $this->class, $this->year);
    $statuses = fn (StudentStatus $to) => inSchool($this->bright, fn () => app(StudentStatusService::class)->change($this->manager, $student->fresh(), $to, 'Test reason'));

    $statuses(StudentStatus::Suspended);
    expect(activeStudents($this->bright))->toBe(1);

    $statuses(StudentStatus::Active);
    $statuses(StudentStatus::Withdrawn);
    expect(activeStudents($this->bright))->toBe(0);

    $history = inSchool($this->bright, fn () => StudentEnrolment::query()->where('student_id', $student->id)->sole());
    expect($history->status)->toBe(EnrolmentStatus::Withdrawn)->and($history->ended_on)->not->toBeNull();

    inSchool($this->bright, fn () => app(EnrolmentService::class)->enrol($this->manager, $student->fresh(), ['academic_year_id' => $this->year->id, 'school_class_id' => $this->class->id]));
    expect(activeStudents($this->bright))->toBe(1)
        ->and(inSchool($this->bright, fn () => StudentEnrolment::query()->where('student_id', $student->id)->count()))->toBe(2);
});

it('does not count deleted, graduated, transferred or inactive students', function () {
    foreach ([StudentStatus::Graduated, StudentStatus::Transferred, StudentStatus::Inactive] as $i => $status) {
        $student = admitStudent($this->bright, $this->manager, $this->class, $this->year, ['first_name' => "S{$i}"]);
        inSchool($this->bright, fn () => app(StudentStatusService::class)->change($this->manager, $student, $status, 'Leaving'));
    }

    expect(activeStudents($this->bright))->toBe(0);

    // A record removed outside the application (soft deleted) is not counted either.
    $student = admitStudent($this->bright, $this->manager, $this->class, $this->year);
    inSchool($this->bright, fn () => Student::query()->whereKey($student->id)->first()->delete());
    expect(activeStudents($this->bright))->toBe(0);
});

it('refuses admission at capacity with a clear message, server side, and accepts it after capacity is added', function () {
    foreach (range(1, 3) as $i) {
        admitStudent($this->bright, $this->manager, $this->class, $this->year, ['first_name' => "S{$i}"]);
    }

    $this->actingAs($this->manager)->post(BRIGHT_SCHOOL.'/students', [
        'first_name' => 'Yaw', 'last_name' => 'Boateng', 'gender' => 'male', 'admit' => true,
        'academic_year_id' => $this->year->id, 'school_class_id' => $this->class->id,
    ])->assertSessionHasErrors(['capacity' => 'The school has reached its permitted capacity of 3 active students. Purchase additional capacity or upgrade the plan in Subscription.']);

    // Nothing was half-created: the applicant record rolled back with the refused enrolment.
    expect(inSchool($this->bright, fn () => Student::query()->where('first_name', 'Yaw')->exists()))->toBeFalse()
        ->and(activeStudents($this->bright))->toBe(3);

    // Admitting an existing applicant is refused the same way.
    $applicant = makeApplicant($this->bright, $this->manager);
    $this->post(BRIGHT_SCHOOL."/students/{$applicant->public_id}/enrol", ['academic_year_id' => $this->year->id, 'school_class_id' => $this->class->id])
        ->assertSessionHasErrors('capacity');

    setCapacity($this->bright, 4);
    $this->post(BRIGHT_SCHOOL."/students/{$applicant->public_id}/enrol", ['academic_year_id' => $this->year->id, 'school_class_id' => $this->class->id])
        ->assertSessionHasNoErrors();
    expect(activeStudents($this->bright))->toBe(4);
});

it('refuses enrolment when the school has no subscription granting access', function () {
    $royalManager = schoolManager($this->royal);
    $class = makeClass($this->royal);

    expect(fn () => admitStudent($this->royal, $royalManager, $class, $this->fixture['royalYear']))
        ->toThrow(ValidationException::class, 'the school does not have an active subscription');
});

it('does not change the count when a student changes class', function () {
    $other = makeClass($this->bright, 'Basic 2');
    $student = admitStudent($this->bright, $this->manager, $this->class, $this->year);

    $this->actingAs($this->manager)->post(BRIGHT_SCHOOL."/students/{$student->public_id}/class", ['school_class_id' => $other->id, 'reason' => 'Moved to the right class'])
        ->assertSessionHasNoErrors();

    expect(activeStudents($this->bright))->toBe(1)
        ->and(inSchool($this->bright, fn () => StudentEnrolment::query()->where('student_id', $student->id)->count()))->toBe(1);
});

it('takes the school row lock before counting, so concurrent admissions are serialised', function () {
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = strtolower($query->sql);
    });

    admitStudent($this->bright, $this->manager, $this->class, $this->year);

    $lock = collect($queries)->search(fn (string $sql) => str_contains($sql, 'from `schools`') && str_contains($sql, 'for update'));
    $count = collect($queries)->search(fn (string $sql) => str_contains($sql, 'from `student_enrolments` inner join `students`'));

    expect($lock)->not->toBeFalse()
        ->and($count)->not->toBeFalse()
        ->and($lock)->toBeLessThan($count);
});

it('enforces at most one active enrolment per student in the database', function () {
    $student = admitStudent($this->bright, $this->manager, $this->class, $this->year);

    expect(fn () => inSchool($this->bright, fn () => (new StudentEnrolment)->forceFill([
        'student_id' => $student->id, 'academic_year_id' => $this->year->id, 'school_class_id' => $this->class->id,
        'status' => EnrolmentStatus::Active, 'enrolled_on' => now(),
    ])->save()))->toThrow(UniqueConstraintViolationException::class);

    expect(fn () => inSchool($this->bright, fn () => app(EnrolmentService::class)->enrol($this->manager, $student->fresh(), ['academic_year_id' => $this->year->id, 'school_class_id' => $this->class->id])))
        ->toThrow(ValidationException::class, 'already enrolled');
});

it('refuses a whole import that would exceed the capacity, and imports it once capacity allows', function () {
    $csv = "first_name,last_name,gender,class_code\n".implode("\n", array_map(fn ($i) => "Student{$i},Mensah,female,BASIC1", range(1, 4)));
    $this->actingAs($this->manager)->post(BRIGHT_SCHOOL.'/students/imports', [
        'file' => UploadedFile::fake()->createWithContent('students.csv', $csv),
        'enrol' => true,
        'academic_year_id' => $this->year->id,
    ])->assertRedirect();

    $import = inSchool($this->bright, fn () => DataImport::query()->sole());
    expect($import->valid_rows)->toBe(4);

    $this->post(BRIGHT_SCHOOL."/students/imports/{$import->public_id}/confirm")->assertSessionHasErrors('capacity');
    expect(activeStudents($this->bright))->toBe(0)
        ->and(inSchool($this->bright, fn () => Student::query()->count()))->toBe(0);

    setCapacity($this->bright, 4);
    $this->post(BRIGHT_SCHOOL."/students/imports/{$import->public_id}/confirm")->assertSessionHasNoErrors();
    expect(activeStudents($this->bright))->toBe(4);
});

it('sends the existing capacity notices when admissions reach the limit', function () {
    foreach (range(1, 3) as $i) {
        admitStudent($this->bright, $this->manager, $this->class, $this->year, ['first_name' => "S{$i}"]);
    }

    expect(inPlatform(fn () => SubscriptionEvent::query()->where('school_id', $this->bright->id)->where('type', 'capacity_reached')->exists()))->toBeTrue();
});

it('shows capacity and the active student count, but never the students, on the platform school page to users with subscription access', function () {
    admitStudent($this->bright, $this->manager, $this->class, $this->year, ['first_name' => 'Zorabelle', 'last_name' => 'Quintanilla']);
    admitStudent($this->bright, $this->manager, $this->class, $this->year, ['first_name' => 'Esi']);
    makeApplicant($this->bright, $this->manager, ['first_name' => 'Kojo']);
    $page = 'http://admin.platform.test/platform/schools/'.$this->bright->public_id;

    // The same figures as the capacity service gives the school: applicants do not count.
    $response = $this->actingAs(makePlatformUser(PlatformRole::SalesAdministrator))->get($page)->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('platform/schools/show')
            ->has('usage.students', 8)
            ->where('usage.students.available', true)
            ->where('usage.students.base', 3)
            ->where('usage.students.additional', 0)
            ->where('usage.students.permitted', 3)
            ->where('usage.students.active', 2)
            ->where('usage.students.remaining', 1)
            ->where('usage.students.percent', 66)
            ->where('usage.students.countAvailable', true));
    expect($response->getContent())->not->toContain('Quintanilla')->not->toContain('Zorabelle')
        ->and(inPlatform(fn () => app(CapacityService::class)->summary($this->bright)))->toMatchArray(['active' => 2, 'permitted' => 3]);

    // A platform user who may see the school but not its subscription gets a notice and no figures.
    $this->actingAs(makePlatformUser(PlatformRole::SupportAdministrator))->get($page)->assertOk()
        ->assertInertia(fn (Assert $p) => $p->has('usage.students', 2)
            ->where('usage.students.available', false)
            ->where('usage.students.message', 'Student figures are visible to users with subscription access.')
            ->missing('usage.students.active')
            ->missing('usage.students.permitted'));
});

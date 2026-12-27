<?php

use App\Enums\People\StaffCategory;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\People\StaffMember;
use App\Models\People\Student;
use App\Models\Platform\School;
use App\Models\User;
use App\Services\People\PeopleSettings;
use App\Services\People\StaffService;
use App\Services\Students\StudentService;

const BRIGHT_SCHOOL = 'http://brightfuture.platform.test/school';
const ROYAL_SCHOOL = 'http://royalacademy.platform.test/school';

/**
 * Two schools on 15 January 2027, each with a current 2026/2027 year. Bright Future has an active Starter
 * subscription whose capacity is set to $capacity and its storage to 100 MB (Phase 13.1: uploads need a configured
 * storage allowance, and plans are seeded without one); Royal Academy has none unless asked.
 *
 * @return array<string, mixed>
 */
function peopleSchools(int $capacity = 5, bool $royalSubscribed = false): array
{
    test()->travelTo(now()->setDate(2027, 1, 15)->setTime(9, 0));
    $fixture = twoSchools();
    seedPlans();
    pricePlan('starter', '300.00');

    foreach (array_filter([$fixture['bright'], $royalSubscribed ? $fixture['royal'] : null]) as $school) {
        activeSubscription($school);
        setCapacity($school, $capacity);
        setStorage($school, 100);
    }

    $fixture['brightYear'] = currentYear($fixture['bright']);
    $fixture['royalYear'] = currentYear($fixture['royal']);

    return $fixture;
}

function setCapacity(School $school, int $capacity): void
{
    inPlatform(fn () => subscriptionOf($school)->forceFill(['student_capacity_override' => $capacity])->save());
}

/** Phase 13.1. The school's own (negotiated) storage allowance in MB; null leaves the plan's storage in force. */
function setStorage(School $school, ?int $mb): void
{
    inPlatform(fn () => subscriptionOf($school)->forceFill(['storage_quota_override_mb' => $mb])->save());
}

function currentYear(School $school): AcademicYear
{
    return inSchool($school, function () {
        $year = (new AcademicYear)->forceFill(['name' => '2026/2027', 'code' => 'Y2627', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active']);
        $year->save();

        return $year;
    });
}

function makeClass(School $school, string $name = 'Basic 1', array $attributes = [], array $streams = []): SchoolClass
{
    return inSchool($school, function () use ($name, $attributes, $streams) {
        $class = SchoolClass::query()->create(['name' => $name, 'code' => strtoupper(str_replace(' ', '', $name)), 'level' => 1, 'status' => 'active'] + $attributes);

        foreach ($streams as $stream) {
            (new ClassStream)->forceFill(['school_class_id' => $class->id, 'name' => $stream, 'status' => 'active'])->save();
        }

        return $class;
    });
}

/**
 * @param  array<string, mixed>  $data
 */
function makeApplicant(School $school, User $actor, array $data = []): Student
{
    return inSchool($school, fn () => app(StudentService::class)->create($actor, $data + ['first_name' => 'Ama', 'last_name' => 'Owusu', 'gender' => 'female']));
}

/**
 * @param  array<string, mixed>  $data
 */
function admitStudent(School $school, User $actor, SchoolClass $class, AcademicYear $year, array $data = [], ?ClassStream $stream = null): Student
{
    return inSchool($school, fn () => app(StudentService::class)->create($actor, $data + ['first_name' => 'Kofi', 'last_name' => 'Asante', 'gender' => 'male'], [
        'academic_year_id' => $year->id,
        'school_class_id' => $class->id,
        'class_stream_id' => $stream?->id,
    ]));
}

function makeTeacher(School $school, User $actor, string $first = 'John', string $last = 'Mensah', StaffCategory $category = StaffCategory::Teaching): StaffMember
{
    return inSchool($school, fn () => app(StaffService::class)->create($actor, $category, ['first_name' => $first, 'last_name' => $last, 'employment_type' => 'full_time']));
}

/**
 * @param  array<string, mixed>  $values
 */
function peopleSettings(School $school, User $actor, array $values): void
{
    inSchool($school, fn () => app(PeopleSettings::class)->update($actor, array_merge(app(PeopleSettings::class)->all(), $values)));
}

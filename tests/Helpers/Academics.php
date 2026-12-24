<?php

use App\Enums\SchoolRole;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\ClassStream;
use App\Models\Academic\GradingSystem;
use App\Models\Academic\SchoolClass;
use App\Models\Academic\Subject;
use App\Models\Examinations\Examination;
use App\Models\Examinations\ExaminationType;
use App\Models\People\StaffMember;
use App\Models\People\Student;
use App\Models\Platform\School;
use App\Models\User;
use App\Services\Academic\ClassService;
use App\Services\Academic\GradingService;
use App\Services\Academic\SubjectService;
use App\Services\Configuration\SchoolConfigurationService;
use App\Services\Examinations\ExaminationService;
use App\Services\Students\StudentService;
use Illuminate\Support\Facades\DB;

/**
 * Two schools on Friday 15 January 2027 (term 2 of 2026/2027), each with three terms: term 1 closed, term 2 active,
 * term 3 planned. Bright Future has room for $capacity students.
 *
 * @return array<string, mixed>
 */
function academicSchools(int $capacity = 50): array
{
    $fixture = peopleSchools($capacity);

    // The base fixture's earlier year gets fixed dates (the factory picks random years), so no date is ambiguous.
    inPlatform(fn () => AcademicYear::query()->where('name', '2025/2026')->update(['start_date' => '2025-09-01', 'end_date' => '2026-07-31', 'status' => 'closed']));

    foreach (['bright', 'royal'] as $key) {
        $fixture[$key.'Terms'] = makeTerms($fixture[$key], $fixture[$key.'Year']);
    }

    return $fixture;
}

/**
 * @return array<int, AcademicTerm> keyed 1..3
 */
function makeTerms(School $school, AcademicYear $year): array
{
    return inSchool($school, function () use ($year) {
        $terms = [];

        foreach ([[1, '2026-09-01', '2026-12-18', 'closed'], [2, '2027-01-05', '2027-04-09', 'active'], [3, '2027-04-26', '2027-07-31', 'planned']] as [$n, $start, $end, $status]) {
            $term = (new AcademicTerm)->forceFill([
                'academic_year_id' => $year->id, 'name' => "Term {$n}", 'code' => "T{$n}", 'term_number' => $n,
                'start_date' => $start, 'end_date' => $end, 'status' => $status, 'closed_at' => $status === 'closed' ? now() : null,
            ]);
            $term->save();
            $terms[$n] = $term;
        }

        return $terms;
    });
}

/** A class at a given level (makeClass() keeps its own default level). */
function classAt(School $school, string $name, int $level, array $streams = []): SchoolClass
{
    $class = makeClass($school, $name, [], $streams);
    inSchool($school, fn () => $class->forceFill(['level' => $level])->save());

    return $class;
}

/** A student admitted on the first day of the year (so they are on every register of the year). */
function enrolStudent(School $school, User $actor, SchoolClass $class, AcademicYear $year, string $first = 'Kofi', string $last = 'Asante', ?ClassStream $stream = null, string $on = '2026-09-01'): Student
{
    return inSchool($school, fn () => app(StudentService::class)->create($actor, ['first_name' => $first, 'last_name' => $last, 'gender' => 'male'], [
        'academic_year_id' => $year->id,
        'school_class_id' => $class->id,
        'class_stream_id' => $stream?->id,
        'enrolled_on' => $on,
    ]));
}

/** A subject taught in the given classes. */
function subjectFor(School $school, User $actor, array $classes, string $name = 'Mathematics', string $code = 'MATH'): Subject
{
    return inSchool($school, function () use ($actor, $classes, $name, $code) {
        $subject = app(SubjectService::class)->create($actor, ['name' => $name, 'code' => $code, 'category' => 'core', 'status' => 'active']);

        foreach ($classes as $class) {
            $existing = DB::table('class_subject')->where('school_class_id', $class->id)->pluck('subject_id')
                ->map(fn ($id) => ['subject_id' => (int) $id, 'is_compulsory' => true])->all();
            app(ClassService::class)->syncSubjects($actor, $class, [...$existing, ['subject_id' => $subject->id, 'is_compulsory' => true]]);
        }

        return $subject;
    });
}

/** A school member with a role and their own teacher record (the link a teacher's account has to their staff record). */
function teacherAccount(School $school, StaffMember $staff, SchoolRole $role = SchoolRole::Teacher): User
{
    $user = User::factory()->create();
    joinSchool($user, $school, $role);
    inSchool($school, fn () => $staff->forceFill(['user_id' => $user->id])->save());

    return $user;
}

function gradingSystem(School $school, User $actor, array $overrides = []): GradingSystem
{
    return inSchool($school, fn () => app(GradingService::class)->create($actor, gradingPayload($overrides)));
}

function examinationType(School $school, User $actor, string $name = 'End of term'): ExaminationType
{
    return inSchool($school, fn () => app(ExaminationService::class)->createType($actor, ['name' => $name]));
}

/**
 * An examination of the given term with continuous assessment (40%, out of 40) and an examination component (60%, out of 100).
 *
 * @param  array<string, mixed>  $overrides
 */
function makeExamination(School $school, User $actor, AcademicTerm $term, ?GradingSystem $grading = null, array $overrides = []): Examination
{
    $grading ??= gradingSystem($school, $actor);
    $type = examinationType($school, $actor, 'Type '.uniqid());

    return inSchool($school, fn () => app(ExaminationService::class)->create($actor, $overrides + [
        'examination_type_id' => $type->id,
        'academic_term_id' => $term->id,
        'grading_system_id' => $grading->id,
        'name' => 'End of term examination',
        'starts_on' => '2027-03-22',
        'ends_on' => '2027-04-02',
        'components' => [
            ['name' => 'Class work', 'max_score' => 40, 'weight' => 40],
            ['name' => 'Examination', 'max_score' => 100, 'weight' => 60],
        ],
    ]));
}

/**
 * @param  array<string, mixed>  $values
 */
function academicSettings(School $school, User $actor, string $category, array $values): void
{
    inSchool($school, function () use ($actor, $category, $values) {
        $service = app(SchoolConfigurationService::class);
        $service->updateSettings($actor, $category, array_merge($service->settings($category)['values'], $values));
    });
}

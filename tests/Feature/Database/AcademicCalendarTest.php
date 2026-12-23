<?php

use App\Enums\AcademicStatus;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Models\Platform\School;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;

it('gives a school several academic years with ordered terms', function () {
    $school = School::factory()->create();
    $year = AcademicYear::factory()->for($school)->create(['name' => '2025/2026']);
    AcademicYear::factory()->for($school)->create(['name' => '2026/2027']);

    foreach ([3, 1, 2] as $number) {
        AcademicTerm::factory()->for($year)->create([
            'school_id' => $school->id,
            'term_number' => $number,
            'name' => "Term {$number}",
        ]);
    }

    expect($school->academicYears()->count())->toBe(2)
        ->and($year->terms()->pluck('term_number')->all())->toBe([1, 2, 3])
        ->and($year->terms()->first()->academicYear->is($year))->toBeTrue()
        ->and($school->academicTerms()->count())->toBe(3);
});

it('does not allow the same academic year name twice in a school but allows it across schools', function () {
    $school = School::factory()->create();
    AcademicYear::factory()->for($school)->create(['name' => '2025/2026']);
    AcademicYear::factory()->create(['name' => '2025/2026']);

    expect(AcademicYear::where('name', '2025/2026')->count())->toBe(2);

    AcademicYear::factory()->for($school)->create(['name' => '2025/2026']);
})->throws(UniqueConstraintViolationException::class);

it('allows only one active academic year per school', function () {
    $school = School::factory()->create();
    AcademicYear::factory()->for($school)->active()->create();

    AcademicYear::factory()->for($school)->active()->create();
})->throws(UniqueConstraintViolationException::class);

it('lets different schools each have an active academic year', function () {
    AcademicYear::factory()->active()->create();
    AcademicYear::factory()->active()->create();

    expect(AcademicYear::active()->count())->toBe(2);
});

it('allows only one active term per school', function () {
    $school = School::factory()->create();
    $year = AcademicYear::factory()->for($school)->create();
    AcademicTerm::factory()->for($year)->active()->create(['school_id' => $school->id, 'term_number' => 1, 'name' => 'Term 1']);

    AcademicTerm::factory()->for($year)->active()->create(['school_id' => $school->id, 'term_number' => 2, 'name' => 'Term 2']);
})->throws(UniqueConstraintViolationException::class);

it('does not allow a term number twice in one academic year', function () {
    $school = School::factory()->create();
    $year = AcademicYear::factory()->for($school)->create();
    AcademicTerm::factory()->for($year)->create(['school_id' => $school->id, 'term_number' => 1, 'name' => 'Term 1']);

    AcademicTerm::factory()->for($year)->create(['school_id' => $school->id, 'term_number' => 1, 'name' => 'First term']);
})->throws(UniqueConstraintViolationException::class);

it('rejects a term whose school differs from its academic year', function () {
    $year = AcademicYear::factory()->create();
    $otherSchool = School::factory()->create();

    AcademicTerm::factory()->for($year)->create(['school_id' => $otherSchool->id]);
})->throws(QueryException::class);

it('rejects academic years that end before they start', function () {
    AcademicYear::factory()->create(['start_date' => '2026-07-01', 'end_date' => '2026-01-01']);
})->throws(QueryException::class);

it('protects academic history from deletion', function () {
    $school = School::factory()->create();
    AcademicYear::factory()->for($school)->create(['status' => AcademicStatus::Closed]);

    $school->forceDelete();
})->throws(QueryException::class);

it('soft deleting a school leaves its academic history untouched', function () {
    $school = School::factory()->create();
    AcademicYear::factory()->for($school)->create();

    $school->delete();

    expect(AcademicYear::where('school_id', $school->id)->count())->toBe(1);
});

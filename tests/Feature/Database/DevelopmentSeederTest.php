<?php

use App\Models\Academic\AcademicYear;
use App\Models\Platform\School;
use Database\Seeders\DevelopmentSchoolSeeder;

it('seeds one fictional development school with its related records', function () {
    $this->seed(DevelopmentSchoolSeeder::class);
    $this->seed(DevelopmentSchoolSeeder::class);

    $school = School::where('slug', 'sample-school')->firstOrFail();

    expect(School::count())->toBe(1)
        ->and($school->profile()->exists())->toBeTrue()
        ->and($school->primaryDomain()->first()->domain)->toBe('sample-school.'.config('tenancy.school_domain_suffix'))
        ->and($school->settings()->count())->toBe(3)
        ->and(AcademicYear::where('school_id', $school->id)->first()->terms()->count())->toBe(3);
});

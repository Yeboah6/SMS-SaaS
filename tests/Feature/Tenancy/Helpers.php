<?php

use App\Enums\DomainVerificationStatus;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Models\Platform\School;
use App\Models\Platform\SchoolDomain;
use App\Services\Tenancy\SchoolContext;

/**
 * Two real schools with domains, an academic year and a term each, created through explicit platform operations.
 *
 * @return array{bright: School, royal: School, brightYear: AcademicYear, royalYear: AcademicYear, brightTerm: AcademicTerm, royalTerm: AcademicTerm}
 */
function twoSchools(): array
{
    return app(SchoolContext::class)->runAsPlatform(function () {
        $bright = School::factory()->active()->create(['name' => 'Bright Future Academy', 'slug' => 'brightfuture']);
        $royal = School::factory()->active()->create(['name' => 'Royal Academy', 'slug' => 'royalacademy']);

        foreach ([[$bright, 'brightfuture.platform.test'], [$royal, 'royalacademy.platform.test']] as [$school, $domain]) {
            SchoolDomain::factory()->for($school)->primary()->create([
                'domain' => $domain,
                'verification_status' => DomainVerificationStatus::Verified,
            ]);
        }

        seedAccessControl();

        $brightYear = AcademicYear::factory()->for($bright)->create(['name' => '2025/2026']);
        $royalYear = AcademicYear::factory()->for($royal)->create(['name' => '2025/2026']);

        return [
            'bright' => $bright,
            'royal' => $royal,
            'brightYear' => $brightYear,
            'royalYear' => $royalYear,
            'brightTerm' => AcademicTerm::factory()->for($brightYear)->create(['term_number' => 1, 'name' => 'Term 1']),
            'royalTerm' => AcademicTerm::factory()->for($royalYear)->create(['term_number' => 1, 'name' => 'Term 1']),
        ];
    });
}

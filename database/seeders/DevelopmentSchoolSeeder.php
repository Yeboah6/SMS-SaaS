<?php

namespace Database\Seeders;

use App\Enums\AcademicStatus;
use App\Enums\DomainType;
use App\Enums\DomainVerificationStatus;
use App\Enums\SchoolStatus;
use App\Enums\SchoolType;
use App\Enums\SettingValueType;
use App\Models\Platform\School;
use App\Services\Authorization\PermissionSynchroniser;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Database\Seeder;

/** Local development data only. The school and all its details are fictional. */
class DevelopmentSchoolSeeder extends Seeder
{
    public function run(): void
    {
        $context = app(SchoolContext::class);

        $school = $context->runAsPlatform(fn () => $this->createSchool());

        $context->runAsPlatform(fn () => app(PermissionSynchroniser::class)->schoolRoles($school));

        $context->runAs($school, fn () => $this->createSchoolData($school));
    }

    private function createSchool(): School
    {
        $school = School::updateOrCreate(['slug' => 'sample-school'], [
            'name' => 'Sample Development School',
            'code' => 'DEV-0001',
            'type' => SchoolType::Private,
            'status' => SchoolStatus::Active,
            'email' => 'office@sample-school.test',
            'phone' => '+233240000000',
            'city' => 'Accra',
            'region' => 'Greater Accra',
            'activated_at' => now(),
        ]);

        $suffix = config('tenancy.school_domain_suffix');

        $school->domains()->updateOrCreate(['domain' => "sample-school.{$suffix}"], [
            'type' => DomainType::Subdomain,
            'is_primary' => true,
            'is_active' => true,
            'verification_status' => DomainVerificationStatus::Verified,
            'verified_at' => now(),
        ]);

        return $school;
    }

    private function createSchoolData(School $school): void
    {
        $school->profile()->updateOrCreate([], [
            'motto' => 'Fictional school for development only',
            'description' => 'This record exists only in local development databases.',
            'founded_year' => 2010,
        ]);

        foreach ([
            ['general', 'school_day_starts_at', '07:30', SettingValueType::String],
            ['general', 'terms_per_year', '3', SettingValueType::Integer],
            ['finance', 'allow_part_payments', 'true', SettingValueType::Boolean],
        ] as [$category, $key, $value, $type]) {
            $school->settings()->updateOrCreate(
                ['category' => $category, 'setting_key' => $key],
                ['setting_value' => $value, 'value_type' => $type],
            );
        }

        $year = $school->academicYears()->updateOrCreate(
            ['name' => '2025/2026'],
            ['start_date' => '2025-09-08', 'end_date' => '2026-07-24', 'status' => AcademicStatus::Active],
        );

        foreach ([
            [1, '2025-09-08', '2025-12-12', AcademicStatus::Closed],
            [2, '2026-01-12', '2026-04-10', AcademicStatus::Active],
            [3, '2026-04-27', '2026-07-24', AcademicStatus::Planned],
        ] as [$number, $start, $end, $status]) {
            $year->terms()->updateOrCreate(
                ['term_number' => $number],
                ['name' => "Term {$number}", 'start_date' => $start, 'end_date' => $end, 'status' => $status],
            );
        }
    }
}

<?php

namespace Database\Seeders;

use App\Enums\MembershipStatus;
use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Models\Platform\School;
use App\Models\User;
use App\Services\Authorization\SchoolMembershipService;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Needed everywhere: the permission catalogue, platform roles and every school's system roles.
        $this->call(AccessControlSeeder::class);
        // The plan catalogue (no prices: they are set by platform administrators once costed).
        $this->call(SubscriptionCatalogueSeeder::class);

        if (! app()->isLocal()) {
            return;
        }

        $this->call(DevelopmentSchoolSeeder::class);

        $this->seedLocalDeveloper();
    }

    /** Local convenience only: one account that is Super Admin and School Administrator of the sample school. */
    private function seedLocalDeveloper(): void
    {
        $context = app(SchoolContext::class);

        $developer = User::query()->where('email', 'developer@example.test')->first()
            ?? User::factory()->create(['name' => 'Local Developer', 'email' => 'developer@example.test']);

        $context->runAsPlatform(fn () => $developer->assignRole(
            Role::query()->where('name', PlatformRole::SuperAdmin->value)->where('school_id', config('access.platform_team_id'))->firstOrFail(),
        ));

        $school = School::query()->where('slug', 'sample-school')->firstOrFail();

        $context->runAs($school, function () use ($developer, $school): void {
            $memberships = app(SchoolMembershipService::class);
            $membership = $memberships->current($developer) ?? $memberships->invite($developer);

            if ($membership->status !== MembershipStatus::Active) {
                $memberships->activate($membership);
            }

            $developer->assignRole(Role::query()->where('name', SchoolRole::SchoolAdministrator->value)->where('school_id', $school->getKey())->firstOrFail());
        });
    }
}

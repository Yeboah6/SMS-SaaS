<?php

namespace Database\Seeders;

use App\Services\Authorization\PermissionSynchroniser;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Database\Seeder;

/**
 * Creates the permission catalogue, the platform roles and the system roles of every existing school.
 * Safe to run repeatedly: existing roles and their permissions are left as they are.
 */
class AccessControlSeeder extends Seeder
{
    public function run(PermissionSynchroniser $synchroniser, SchoolContext $context): void
    {
        $context->runAsPlatform(function () use ($synchroniser): void {
            $synchroniser->grantNewDefaults($synchroniser->permissions());
            $synchroniser->platformRoles();
            $synchroniser->allSchools();
        });
    }
}

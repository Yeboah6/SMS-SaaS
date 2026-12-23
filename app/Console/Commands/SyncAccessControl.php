<?php

namespace App\Console\Commands;

use App\Services\Authorization\PermissionSynchroniser;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Console\Command;

class SyncAccessControl extends Command
{
    protected $signature = 'access:sync';

    protected $description = 'Create missing permissions and roles, and give new permissions to the system roles whose defaults include them. Existing role customisations are left alone.';

    public function handle(PermissionSynchroniser $synchroniser, SchoolContext $context): int
    {
        $context->runAsPlatform(function () use ($synchroniser): void {
            $new = $synchroniser->permissions();
            $synchroniser->platformRoles();
            $synchroniser->allSchools();
            $synchroniser->grantNewDefaults($new);

            $this->info(count($new) === 0 ? 'Permissions are up to date.' : 'Added permissions: '.implode(', ', $new));
        });

        return self::SUCCESS;
    }
}

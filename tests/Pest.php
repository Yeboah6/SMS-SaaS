<?php

use App\Services\Tenancy\SchoolContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)
    ->beforeEach(fn () => app(SchoolContext::class)->markPlatform())
    ->in('Feature/Database');

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature/Tenancy', 'Feature/Access', 'Feature/Platform', 'Feature/Subscriptions', 'Feature/Payments', 'Feature/Onboarding', 'Feature/People', 'Feature/Academics', 'Feature/Finance', 'Feature/Inventory', 'Feature/Portal', 'Feature/Communication', 'Feature/Sms', 'Feature/Storage', 'Feature/Reports', 'Feature/Audit', 'Feature/Security', 'Feature/Validation');

pest()->extend(TestCase::class)->in('Feature/Schema');

require_once __DIR__.'/Helpers/Access.php';
require_once __DIR__.'/Helpers/Platform.php';
require_once __DIR__.'/Helpers/Subscriptions.php';
require_once __DIR__.'/Helpers/Payments.php';
require_once __DIR__.'/Helpers/Onboarding.php';
require_once __DIR__.'/Helpers/People.php';
require_once __DIR__.'/Helpers/Academics.php';
require_once __DIR__.'/Helpers/Finance.php';
require_once __DIR__.'/Helpers/Portal.php';
require_once __DIR__.'/Helpers/Sms.php';
require_once __DIR__.'/Feature/Tenancy/Helpers.php';

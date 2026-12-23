<?php

namespace App\Console\Commands;

use App\Services\Onboarding\PublicRegistrationService;
use App\Services\Onboarding\SchoolOnboardingService;
use Illuminate\Console\Command;

class ProcessOnboarding extends Command
{
    protected $signature = 'onboarding:process';

    protected $description = 'Expire unconfirmed school registrations, email set-up reminders after a quiet spell and mark long-idle onboarding as abandoned. Idempotent; safe to re-run.';

    public function handle(PublicRegistrationService $registrations, SchoolOnboardingService $onboarding): int
    {
        $expired = $registrations->expireStale();
        $result = $onboarding->process();

        $this->line(sprintf('%-14s %d', 'expired', $expired));
        $this->line(sprintf('%-14s %d', 'reminded', $result['reminded']));
        $this->line(sprintf('%-14s %d', 'abandoned', $result['abandoned']));

        return self::SUCCESS;
    }
}

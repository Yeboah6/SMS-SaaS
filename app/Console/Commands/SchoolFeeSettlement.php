<?php

namespace App\Console\Commands;

use App\Models\Platform\School;
use App\Services\Finance\FinanceSettings;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Console\Command;

/**
 * Links a school's own settlement subaccount for online fee payments. School fees paid online settle to this
 * subaccount, never to the platform's account; until one is linked, online fee payment stays off for the school.
 * Only the platform operator runs this (after checking the subaccount with the provider), so a school user cannot
 * redirect fee money.
 */
class SchoolFeeSettlement extends Command
{
    protected $signature = 'school-fees:settlement
        {school : School id or slug}
        {provider : paystack or flutterwave}
        {code? : The provider subaccount code (leave out to show the current link)}
        {--unlink : Remove the link and turn online fee payment off for this provider}';

    protected $description = "Link (or unlink) a school's settlement subaccount for online school-fee payments.";

    public function handle(FinanceSettings $settings, SchoolContext $context): int
    {
        $key = (string) $this->argument('school');
        $school = School::query()->where('slug', $key)->orWhere('id', ctype_digit($key) ? (int) $key : 0)->first();
        $provider = strtolower((string) $this->argument('provider'));

        if ($school === null) {
            $this->error('No school with that id or slug.');

            return self::FAILURE;
        }

        if (! in_array($provider, FinanceSettings::PROVIDERS, true)) {
            $this->error('Provider must be one of: '.implode(', ', FinanceSettings::PROVIDERS).'.');

            return self::INVALID;
        }

        $code = $this->argument('code');

        if ($this->option('unlink')) {
            $settings->setSubaccount($school, $provider, null);
            $this->info("Online {$provider} fee payments are now off for {$school->name}.");

            return self::SUCCESS;
        }

        if ($code === null) {
            $current = $context->runAs($school, fn () => $settings->subaccount($provider));
            $this->line($current === null ? "No {$provider} subaccount is linked for {$school->name}." : "{$school->name} settles {$provider} fee payments to {$current}.");

            return self::SUCCESS;
        }

        if (! preg_match('/^[A-Za-z0-9_-]{3,100}$/', (string) $code)) {
            $this->error('That does not look like a subaccount code.');

            return self::INVALID;
        }

        $settings->setSubaccount($school, $provider, (string) $code);
        $this->info("{$school->name} now settles {$provider} fee payments to {$code}.");

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Enums\Finance\FeeCheckoutStatus;
use App\Models\Finance\FeeCheckout;
use App\Models\Platform\School;
use App\Services\Finance\FeeCheckoutService;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Re-verifies open online school-fee checkouts with their provider (in case the payer never came back and no webhook
 * arrived), records the payments that succeeded and expires the abandoned ones. Each checkout is verified inside its
 * own school. Idempotent; safe to re-run.
 */
class ProcessSchoolFeeCheckouts extends Command
{
    protected $signature = 'school-fees:process {--limit=200 : Most checkouts to check in one run}';

    protected $description = 'Re-verify open online school-fee checkouts with the payment provider.';

    public function handle(FeeCheckoutService $checkouts, SchoolContext $context): int
    {
        $lock = Cache::lock('school-fees:process', 1800);

        if (! $lock->get()) {
            $this->warn('School-fee checkout processing is already running.');

            return self::SUCCESS;
        }

        $checked = 0;

        try {
            $open = $context->runAsPlatform(fn () => FeeCheckout::query()->withoutSchoolScope()
                ->whereIn('status', [FeeCheckoutStatus::Pending->value, FeeCheckoutStatus::Initializing->value])
                ->where('created_at', '<=', now()->subMinutes(10))
                ->where(fn ($q) => $q->whereNull('last_checked_at')->orWhere('last_checked_at', '<=', now()->subMinutes(30)))
                ->orderBy('id')->limit(max(1, (int) $this->option('limit')))->get(['id', 'school_id']));

            foreach ($open->groupBy('school_id') as $schoolId => $rows) {
                $school = School::query()->find($schoolId);

                if ($school === null) {
                    continue;
                }

                $context->runAs($school, function () use ($rows, $checkouts, &$checked): void {
                    foreach (FeeCheckout::query()->whereIn('id', $rows->pluck('id'))->get() as $checkout) {
                        $checkouts->verify($checkout, 'scheduler');
                        $checked++;
                    }
                });
            }
        } finally {
            $lock->release();
        }

        $this->line("checked {$checked}");

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Services\Subscriptions\SmsAllowanceService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class AllocateSmsAllowances extends Command
{
    protected $signature = 'subscriptions:allocate-sms';

    protected $description = 'Allocate the included SMS allowance for each school\'s active academic term (once per school and term).';

    public function handle(SmsAllowanceService $allowances): int
    {
        $lock = Cache::lock('subscriptions:allocate-sms', 1800);

        if (! $lock->get()) {
            $this->warn('SMS allowance allocation is already running.');

            return self::SUCCESS;
        }

        try {
            $results = $allowances->allocateDue();

            foreach ($results ?: ['nothing_to_do' => 0] as $outcome => $count) {
                $this->line(sprintf('%-18s %d', $outcome, $count));
            }
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}

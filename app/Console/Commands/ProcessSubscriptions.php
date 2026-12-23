<?php

namespace App\Console\Commands;

use App\Services\Subscriptions\SubscriptionProcessor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class ProcessSubscriptions extends Command
{
    protected $signature = 'subscriptions:process {--only=* : Run only these tasks (trials, trial-reminders, quotes, renewals, period-ends, grace-reminders, grace-expiry)}';

    protected $description = 'Expire trials and grace periods, raise renewals, roll billing periods over and send due reminders. Idempotent; safe to re-run.';

    public function handle(SubscriptionProcessor $processor): int
    {
        $only = $this->option('only') ?: null;

        if ($only !== null && array_diff($only, SubscriptionProcessor::TASKS) !== []) {
            $this->error('Unknown task. Use: '.implode(', ', SubscriptionProcessor::TASKS));

            return self::INVALID;
        }

        $lock = Cache::lock('subscriptions:process', 1800);

        if (! $lock->get()) {
            $this->warn('Subscription processing is already running.');

            return self::SUCCESS;
        }

        try {
            foreach ($processor->run($only) as $task => $count) {
                $this->line(sprintf('%-16s %d', $task, $count));
            }
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}

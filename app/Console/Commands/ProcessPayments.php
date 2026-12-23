<?php

namespace App\Console\Commands;

use App\Services\Payments\PaymentProcessor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class ProcessPayments extends Command
{
    protected $signature = 'payments:process {--only=* : Run only these tasks (attempts, invoices, refunds)}';

    protected $description = 'Re-verify open payment attempts with their provider, mark overdue invoices and refresh open refunds. Idempotent; safe to re-run.';

    public function handle(PaymentProcessor $processor): int
    {
        $only = $this->option('only') ?: null;

        if ($only !== null && array_diff($only, PaymentProcessor::TASKS) !== []) {
            $this->error('Unknown task. Use: '.implode(', ', PaymentProcessor::TASKS));

            return self::INVALID;
        }

        $lock = Cache::lock('payments:process', 1800);

        if (! $lock->get()) {
            $this->warn('Payment processing is already running.');

            return self::SUCCESS;
        }

        try {
            foreach ($processor->run($only) as $task => $count) {
                $this->line(sprintf('%-10s %d', $task, $count));
            }
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}

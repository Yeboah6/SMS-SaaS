<?php

namespace App\Services\Payments;

use App\Enums\Payments\PaymentAttemptStatus;
use App\Enums\Payments\RefundStatus;
use App\Models\Payments\PaymentAttempt;
use App\Models\Payments\Refund;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Scheduled payment housekeeping (payments:process). Every task only asks providers or moves dates forward, so a
 * re-run is harmless: nothing is marked paid without a matching provider success.
 */
class PaymentProcessor
{
    public const TASKS = ['attempts', 'invoices', 'refunds'];

    public function __construct(
        private readonly SchoolContext $context,
        private readonly PaymentVerificationService $verification,
        private readonly InvoiceService $invoices,
        private readonly RefundService $refunds,
        private readonly PaymentNotifier $notifier,
    ) {}

    /**
     * @param  array<int, string>|null  $only
     * @return array<string, int>
     */
    public function run(?array $only = null): array
    {
        return $this->context->runAsPlatform(function () use ($only) {
            $results = [];

            foreach (self::TASKS as $task) {
                if ($only !== null && ! in_array($task, $only, true)) {
                    continue;
                }

                $results[$task] = match ($task) {
                    'attempts' => $this->openAttempts(),
                    'invoices' => $this->overdueInvoices(),
                    'refunds' => $this->openRefunds(),
                };
            }

            return $results;
        });
    }

    /** Re-checks attempts that have had no final answer for a while (missed webhooks, abandoned checkouts). */
    private function openAttempts(): int
    {
        $attempts = PaymentAttempt::query()->withoutSchoolScope()
            ->whereIn('status', [PaymentAttemptStatus::Initializing->value, PaymentAttemptStatus::Pending->value, PaymentAttemptStatus::Unknown->value])
            ->where('started_at', '<', now()->subMinutes(5))
            ->where(fn ($q) => $q->whereNull('last_checked_at')->orWhere('last_checked_at', '<', now()->subMinutes(10)))
            ->orderBy('started_at')->limit(100)->get();

        foreach ($attempts as $attempt) {
            try {
                $this->verification->verifyAttempt($attempt, 'scheduler');
            } catch (Throwable $e) {
                Log::error('payments.scheduled_verification_failed', ['attempt' => $attempt->reference, 'error' => class_basename($e)]);
            }
        }

        return $attempts->count();
    }

    private function overdueInvoices(): int
    {
        $overdue = $this->invoices->markOverdue();

        foreach ($overdue as $invoice) {
            $this->notifier->send($invoice->school_id, 'invoice_overdue', 'Invoice overdue', "Invoice {$invoice->number} for {$invoice->money()} is past its due date.");
        }

        return count($overdue);
    }

    private function openRefunds(): int
    {
        $refunds = Refund::query()->withoutSchoolScope()
            ->whereIn('status', [RefundStatus::Pending->value, RefundStatus::Processing->value])
            ->whereNotNull('provider_refund_reference')
            ->where(fn ($q) => $q->whereNull('last_checked_at')->orWhere('last_checked_at', '<', now()->subMinutes(30)))
            ->limit(100)->get();

        foreach ($refunds as $refund) {
            $this->refunds->refresh($refund, 'scheduler');
        }

        return $refunds->count();
    }
}

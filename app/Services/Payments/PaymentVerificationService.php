<?php

namespace App\Services\Payments;

use App\Contracts\Subscriptions\PaymentOutcomeReceiver;
use App\Enums\Payments\PaymentAttemptStatus;
use App\Enums\Payments\PaymentPurpose;
use App\Enums\Payments\PaymentStatus;
use App\Exceptions\Payments\GatewayException;
use App\Models\Payments\Invoice;
use App\Models\Payments\Payment;
use App\Models\Payments\PaymentAttempt;
use App\Models\Platform\School;
use App\Services\Payments\Gateways\GatewayTransaction;
use App\Services\Subscriptions\Payments\FailedPayment;
use App\Services\Tenancy\SchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Asks the provider what happened to an attempt and records the answer. This is the only path to a successful
 * payment: webhooks, the customer's return from checkout, the scheduler and administrators all end up here, and a
 * success is applied only when the provider's own record matches the reference, currency, amount and our metadata.
 * A customer reaching the success URL proves nothing by itself.
 */
class PaymentVerificationService
{
    public function __construct(
        private readonly PaymentGatewayManager $gateways,
        private readonly PaymentFulfilmentService $fulfilment,
        private readonly InvoiceService $invoices,
        private readonly PaymentOutcomeReceiver $receiver,
        private readonly PaymentNotifier $notifier,
        private readonly SchoolContext $context,
    ) {}

    /**
     * Verifies every attempt of a payment that might still change. Returns the refreshed payment.
     */
    public function verifyPayment(Payment $payment, string $source): Payment
    {
        $attempts = PaymentAttempt::query()->forSchool($payment->school_id)->where('payment_id', $payment->getKey())
            ->where('status', '!=', PaymentAttemptStatus::Successful->value)
            ->where(fn ($q) => $q->whereIn('status', [PaymentAttemptStatus::Initializing->value, PaymentAttemptStatus::Pending->value, PaymentAttemptStatus::Unknown->value])
                ->orWhere('started_at', '>=', now()->subDays(2)))
            ->orderBy('attempt_number')->get();

        foreach ($attempts as $attempt) {
            $this->verifyAttempt($attempt, $source);
        }

        return $payment->refresh();
    }

    /**
     * Verifies one attempt with its provider. Provider errors leave the attempt as it was (it will be checked again).
     */
    public function verifyAttempt(PaymentAttempt $attempt, string $source): PaymentAttempt
    {
        $school = School::query()->findOrFail($attempt->school_id);

        return $this->context->runAs($school, function () use ($attempt, $source) {
            $gateway = $this->gateways->get($attempt->provider);

            try {
                $transaction = $gateway->verify($attempt->reference, $attempt->provider_transaction_id);
            } catch (GatewayException $e) {
                $attempt->forceFill(['last_checked_at' => now()])->save();
                Log::info('payments.verification_deferred', ['attempt' => $attempt->reference, 'provider' => $attempt->provider, 'kind' => $e->kind, 'source' => $source]);

                return $attempt;
            }

            $this->apply($attempt, $transaction, $source);

            return $attempt->refresh();
        });
    }

    private function apply(PaymentAttempt $attempt, GatewayTransaction $transaction, string $source): void
    {
        $payment = Payment::query()->forSchool($attempt->school_id)->findOrFail($attempt->payment_id);

        if (! $transaction->found) {
            $this->notFound($payment, $attempt);

            return;
        }

        $attempt->forceFill([
            'provider_status' => $transaction->providerStatus !== null ? mb_substr($transaction->providerStatus, 0, 40) : $attempt->provider_status,
            'provider_transaction_id' => $transaction->transactionId ?? $attempt->provider_transaction_id,
            'method' => $transaction->method ?? $attempt->method,
            'last_checked_at' => now(),
        ])->save();
        $payment->forceFill(['last_verified_at' => now()])->save();

        match ($transaction->status) {
            PaymentStatus::Successful => $this->successful($payment, $attempt, $transaction, $source),
            PaymentStatus::Failed, PaymentStatus::Cancelled => $this->failed($payment, $attempt, $transaction->message ?? 'The payment was declined.'),
            PaymentStatus::Expired => $this->expired($payment, $attempt),
            PaymentStatus::Reversed => $this->reversed($payment, $attempt),
            PaymentStatus::Refunded, PaymentStatus::PartiallyRefunded => null, // refunds are tracked through the refunds table
            default => $this->stillPending($payment, $attempt, $transaction),
        };
    }

    private function successful(Payment $payment, PaymentAttempt $attempt, GatewayTransaction $transaction, string $source): void
    {
        $problem = $this->mismatch($payment, $attempt, $transaction);

        if ($problem !== null) {
            DB::transaction(function () use ($payment, $attempt, $problem) {
                $attempt->forceFill(['status' => PaymentAttemptStatus::Successful, 'completed_at' => $attempt->completed_at ?? now()])->save();
                $payment->forceFill(['review_status' => 'review', 'review_reason' => mb_substr($problem, 0, 250)])->save();
            });
            Log::warning('payments.verification_mismatch', ['attempt' => $attempt->reference, 'problem' => $problem]);
            $this->notifier->send($payment->school_id, 'payment_review', 'Payment needs review', "Payment {$payment->reference} could not be matched automatically: {$problem}", true, false);

            return;
        }

        $this->fulfilment->fulfil($payment, $attempt, $transaction, $source);
    }

    /** Why a provider "success" cannot be trusted for this attempt, or null when it matches exactly. */
    private function mismatch(Payment $payment, PaymentAttempt $attempt, GatewayTransaction $transaction): ?string
    {
        if ($transaction->reference !== $attempt->reference) {
            return 'The provider returned a different reference.';
        }

        if ($transaction->amount === null) {
            return 'The provider did not return an amount.';
        }

        if ($transaction->amount->currency !== $payment->currency) {
            return "Currency mismatch: expected {$payment->currency}, provider reported {$transaction->amount->currency}.";
        }

        if (! $transaction->amount->equals($payment->money())) {
            return 'Amount mismatch: expected '.$payment->money().', provider reported '.$transaction->amount.'.';
        }

        $metaReference = $transaction->metadata['payment_reference'] ?? null;

        if ($metaReference !== null && (string) $metaReference !== $payment->reference) {
            return 'The provider metadata belongs to another payment.';
        }

        return null;
    }

    private function failed(Payment $payment, PaymentAttempt $attempt, string $reason): void
    {
        if ($attempt->status === PaymentAttemptStatus::Successful) {
            return; // A confirmed success is never downgraded by a later, out-of-order answer.
        }

        $wasOpen = ! $attempt->status->isFinal();

        $paymentFailed = DB::transaction(function () use ($payment, $attempt, $reason) {
            $payment = Payment::query()->forSchool($payment->school_id)->lockForUpdate()->findOrFail($payment->getKey());
            $attempt->forceFill(['status' => PaymentAttemptStatus::Failed, 'failure_reason' => mb_substr($reason, 0, 250), 'completed_at' => $attempt->completed_at ?? now()])->save();

            return $this->closeIfNothingOpen($payment, PaymentStatus::Failed);
        });

        if ($wasOpen && $paymentFailed) {
            $this->receiver->paymentFailed(new FailedPayment(
                billingActionReference: $this->billingActionReference($payment),
                provider: $attempt->provider,
                providerEventId: $attempt->reference,
                reason: mb_substr($reason, 0, 250),
                failedAt: CarbonImmutable::now(),
            ));

            // Renewal failures are already announced by the subscription engine (renewal_failed).
            if ($payment->purpose !== PaymentPurpose::Renewal) {
                $this->notifier->send($payment->school_id, 'payment_failed', 'Payment failed', "Payment {$payment->reference} ({$payment->money()}) was not completed: {$reason}");
            }
        }
    }

    private function expired(Payment $payment, PaymentAttempt $attempt): void
    {
        if ($attempt->status->isFinal()) {
            return;
        }

        DB::transaction(function () use ($payment, $attempt) {
            $payment = Payment::query()->forSchool($payment->school_id)->lockForUpdate()->findOrFail($payment->getKey());
            $attempt->forceFill(['status' => PaymentAttemptStatus::Expired, 'failure_reason' => 'The checkout was not completed in time.', 'completed_at' => now()])->save();
            $this->closeIfNothingOpen($payment, PaymentStatus::Expired);
        });
    }

    private function reversed(Payment $payment, PaymentAttempt $attempt): void
    {
        DB::transaction(function () use ($payment, $attempt) {
            $payment = Payment::query()->forSchool($payment->school_id)->lockForUpdate()->findOrFail($payment->getKey());

            if ($payment->provider_reference === $attempt->reference && $payment->status->isPaid()) {
                // Money taken back by the provider (e.g. a dispute). Entitlements are not reversed automatically.
                $payment->forceFill(['status' => PaymentStatus::Reversed, 'review_status' => 'review', 'review_reason' => 'The provider reversed this payment.'])->save();

                return;
            }

            if (! $attempt->status->isFinal()) {
                $attempt->forceFill(['status' => PaymentAttemptStatus::Failed, 'failure_reason' => 'Reversed by the provider.', 'completed_at' => now()])->save();
                $this->closeIfNothingOpen($payment, PaymentStatus::Failed);
            }
        });

        if ($attempt->refresh()->status === PaymentAttemptStatus::Successful) {
            $this->notifier->send($payment->school_id, 'payment_reversed', 'Payment reversed', "Payment {$payment->reference} was reversed by the provider and needs review.", true, false);
        }
    }

    private function stillPending(Payment $payment, PaymentAttempt $attempt, GatewayTransaction $transaction): void
    {
        if ($attempt->status->isFinal()) {
            return;
        }

        $abandoned = $transaction->status === PaymentStatus::Pending
            && $attempt->started_at !== null
            && $attempt->started_at->lt(now()->subMinutes((int) config('payments.pending_attempt_minutes', 30)));

        if ($abandoned) {
            $this->expired($payment, $attempt);

            return;
        }

        DB::transaction(function () use ($payment, $attempt, $transaction) {
            if (in_array($attempt->status, [PaymentAttemptStatus::Unknown, PaymentAttemptStatus::Initializing], true)) {
                $attempt->forceFill(['status' => PaymentAttemptStatus::Pending])->save();
            }

            if ($transaction->status === PaymentStatus::Processing && $payment->status === PaymentStatus::Pending) {
                $payment->forceFill(['status' => PaymentStatus::Processing])->save();
            }
        });
    }

    private function notFound(Payment $payment, PaymentAttempt $attempt): void
    {
        $attempt->forceFill(['last_checked_at' => now()])->save();

        if ($attempt->status->isFinal()) {
            return;
        }

        // Unknown/initializing: the checkout link never reached the customer, so nothing can have been paid with it.
        if (in_array($attempt->status, [PaymentAttemptStatus::Unknown, PaymentAttemptStatus::Initializing], true)) {
            DB::transaction(function () use ($payment, $attempt) {
                $payment = Payment::query()->forSchool($payment->school_id)->lockForUpdate()->findOrFail($payment->getKey());
                $attempt->forceFill(['status' => PaymentAttemptStatus::Failed, 'failure_reason' => 'The provider has no record of this payment attempt.', 'completed_at' => now()])->save();
                $this->closeIfNothingOpen($payment, PaymentStatus::Failed);
            });

            return;
        }

        // Pending hosted checkout that the customer has not paid yet (Flutterwave only creates the transaction on payment).
        if ($attempt->started_at !== null && $attempt->started_at->lt(now()->subMinutes((int) config('payments.pending_attempt_minutes', 30)))) {
            $this->expired($payment, $attempt);
        }
    }

    /**
     * When no attempt of an unpaid payment is still open, the payment takes the final status. Returns whether it did.
     */
    private function closeIfNothingOpen(Payment $payment, PaymentStatus $status): bool
    {
        if ($payment->status->isPaid() || $payment->status === PaymentStatus::Reversed) {
            return false;
        }

        $open = PaymentAttempt::query()->forSchool($payment->school_id)->where('payment_id', $payment->getKey())
            ->whereIn('status', [PaymentAttemptStatus::Initializing->value, PaymentAttemptStatus::Pending->value, PaymentAttemptStatus::Unknown->value])->exists();

        if ($open) {
            return false;
        }

        $payment->forceFill(['status' => $status, 'failed_at' => now(), 'checkout_url' => null])->save();

        $invoice = Invoice::query()->forSchool($payment->school_id)->find($payment->invoice_id);

        if ($invoice !== null) {
            $this->invoices->releasePending($invoice);
        }

        return true;
    }

    private function billingActionReference(Payment $payment): string
    {
        return (string) $payment->billingAction()->withoutGlobalScopes()->value('reference');
    }
}

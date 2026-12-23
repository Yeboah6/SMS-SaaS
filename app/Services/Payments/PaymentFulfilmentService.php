<?php

namespace App\Services\Payments;

use App\Contracts\Subscriptions\PaymentOutcomeReceiver;
use App\Enums\Payments\PaymentAttemptStatus;
use App\Enums\Payments\PaymentStatus;
use App\Exceptions\Subscriptions\PaymentOutcomeRejected;
use App\Models\Payments\Invoice;
use App\Models\Payments\Payment;
use App\Models\Payments\PaymentAttempt;
use App\Models\Payments\Receipt;
use App\Models\Platform\School;
use App\Services\Audit\AuditLogger;
use App\Services\Payments\Gateways\GatewayTransaction;
use App\Services\Subscriptions\Payments\VerifiedPayment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Applies a verified, matching provider success exactly once. The Phase 6 PaymentOutcomeReceiver does the subscription
 * work (activation, renewal, upgrade, add-ons, SMS credits); this service records the payment, the invoice and the
 * receipt around it. Re-delivery of the same success changes nothing; a second successful attempt for an already paid
 * invoice is flagged as a duplicate for review (and refund) instead of being applied again.
 */
class PaymentFulfilmentService
{
    public function __construct(
        private readonly PaymentOutcomeReceiver $receiver,
        private readonly InvoiceService $invoices,
        private readonly PaymentReferenceGenerator $references,
        private readonly PaymentNotifier $notifier,
        private readonly AuditLogger $audit,
        private readonly PaymentGatewayManager $gateways,
    ) {}

    public function fulfil(Payment $payment, PaymentAttempt $attempt, GatewayTransaction $transaction, string $source): void
    {
        $outcome = DB::transaction(function () use ($payment, $attempt, $transaction) {
            $payment = Payment::query()->forSchool($payment->school_id)->lockForUpdate()->findOrFail($payment->getKey());
            $attempt = PaymentAttempt::query()->forSchool($payment->school_id)->lockForUpdate()->findOrFail($attempt->getKey());

            if ($payment->status->isPaid() || $payment->status === PaymentStatus::Reversed) {
                if ($payment->provider_reference === $attempt->reference) {
                    if ($attempt->status !== PaymentAttemptStatus::Successful) {
                        $attempt->forceFill(['status' => PaymentAttemptStatus::Successful, 'completed_at' => now()])->save();
                    }

                    return ['result' => 'already_applied', 'payment' => $payment];
                }

                if ($attempt->status === PaymentAttemptStatus::Successful && $payment->needsReview()) {
                    return ['result' => 'already_applied', 'payment' => $payment];
                }

                $attempt->forceFill(['status' => PaymentAttemptStatus::Successful, 'completed_at' => now()])->save();
                $payment->forceFill([
                    'review_status' => 'review',
                    'review_reason' => "Duplicate payment: attempt {$attempt->reference} also succeeded after {$payment->provider_reference}. Refund one of them.",
                ])->save();

                return ['result' => 'duplicate', 'payment' => $payment];
            }

            $paidAt = $transaction->paidAt ?? CarbonImmutable::now();

            $attempt->forceFill(['status' => PaymentAttemptStatus::Successful, 'completed_at' => now(), 'failure_reason' => null])->save();
            $payment->forceFill([
                'status' => PaymentStatus::Successful,
                'provider' => $attempt->provider,
                'method' => $transaction->method ?? $attempt->method,
                'provider_reference' => $attempt->reference,
                'provider_transaction_id' => $transaction->transactionId ?? $attempt->provider_transaction_id,
                'paid_at' => $paidAt,
                'failed_at' => null,
                'checkout_url' => null,
                'last_verified_at' => now(),
            ])->save();

            $applied = true;

            try {
                $this->receiver->paymentSucceeded(new VerifiedPayment(
                    billingActionReference: (string) $payment->billingAction()->withoutGlobalScopes()->value('reference'),
                    provider: $attempt->provider,
                    providerReference: $attempt->reference,
                    amount: $transaction->amount ?? $payment->money(),
                    paidAt: CarbonImmutable::instance($paidAt),
                ));
            } catch (PaymentOutcomeRejected $e) {
                // The money was received but the request can no longer be applied (cancelled, expired quote, ...).
                $applied = false;
                $payment->forceFill(['review_status' => 'review', 'review_reason' => mb_substr('Paid but not applied: '.$e->getMessage(), 0, 250)])->save();
            }

            $invoice = Invoice::query()->forSchool($payment->school_id)->lockForUpdate()->find($payment->invoice_id);

            if ($applied) {
                $payment->forceFill(['fulfilled_at' => now()])->save();

                if ($invoice !== null) {
                    $this->invoices->markPaid($invoice, $payment->money());
                }
            }

            $this->issueReceipt($payment, $invoice);

            return ['result' => $applied ? 'fulfilled' : 'not_applied', 'payment' => $payment];
        });

        /** @var Payment $paid */
        $paid = $outcome['payment'];
        $school = School::query()->find($paid->school_id);

        match ($outcome['result']) {
            'fulfilled' => $this->announce($paid, $school, $attempt, $source),
            'not_applied' => $this->flagged($paid, $school, 'payment.not_applied', 'Payment received but not applied', "Payment {$paid->reference} was received but could not be applied and needs review."),
            'duplicate' => $this->flagged($paid, $school, 'payment.duplicate', 'Duplicate payment received', "Payment {$paid->reference} was paid more than once and needs a refund review."),
            default => null,
        };
    }

    /** One receipt per confirmed payment, numbered once and never changed. */
    public function issueReceipt(Payment $payment, ?Invoice $invoice): Receipt
    {
        $existing = Receipt::query()->forSchool($payment->school_id)->where('payment_id', $payment->getKey())->first();

        if ($existing !== null) {
            return $existing;
        }

        $receipt = (new Receipt)->forceFill([
            'number' => $this->references->receipt(),
            'school_id' => $payment->school_id,
            'payment_id' => $payment->getKey(),
            'invoice_id' => $invoice?->getKey(),
            'currency' => $payment->currency,
            'amount' => $payment->amount,
            'issued_at' => now(),
            'snapshot' => [
                'issuer' => $invoice?->snapshot['issuer'] ?? ['name' => (string) config('payments.issuer.name')],
                'received_from' => $invoice?->snapshot['billed_to'] ?? null,
                'invoice_number' => $invoice?->number,
                'payment_reference' => $payment->reference,
                'provider_reference' => $payment->provider_reference,
                'provider' => $this->providerLabel((string) $payment->provider),
                'method' => $payment->method,
                'paid_at' => $payment->paid_at?->toIso8601String(),
                'items' => $invoice?->snapshot['items'] ?? [['description' => $payment->description, 'amount' => $payment->money()->amount()]],
            ],
        ]);
        $receipt->save();

        return $receipt;
    }

    private function announce(Payment $payment, ?School $school, PaymentAttempt $attempt, string $source): void
    {
        $this->audit->record('subscription.payment_succeeded', $payment, [
            'payment' => $payment->reference, 'attempt' => $attempt->reference, 'provider' => $payment->provider,
            'amount' => $payment->amount, 'currency' => $payment->currency, 'purpose' => $payment->purpose->value, 'source' => $source,
        ], $school);
        Log::info('payments.fulfilled', ['payment' => $payment->reference, 'attempt' => $attempt->reference, 'source' => $source]);

        $this->notifier->send($payment->school_id, 'payment_received', 'Payment received', "Payment {$payment->reference} of {$payment->money()} was received. Thank you.");
    }

    private function flagged(Payment $payment, ?School $school, string $action, string $title, string $body): void
    {
        $this->audit->record($action, $payment, ['payment' => $payment->reference, 'reason' => $payment->review_reason], $school);
        Log::warning('payments.review_required', ['payment' => $payment->reference, 'reason' => $payment->review_reason]);
        $this->notifier->send($payment->school_id, 'payment_review', $title, $body, true, false);
    }

    private function providerLabel(string $provider): string
    {
        try {
            return $this->gateways->get($provider)->label();
        } catch (\InvalidArgumentException) {
            return $provider;
        }
    }
}

<?php

namespace App\Services\Payments;

use App\Enums\Payments\PaymentAttemptStatus;
use App\Enums\Payments\WebhookEventStatus;
use App\Exceptions\Payments\GatewayException;
use App\Jobs\Payments\ProcessPaymentWebhook;
use App\Models\Payments\Payment;
use App\Models\Payments\PaymentAttempt;
use App\Models\Payments\PaymentWebhookEvent;
use App\Models\Platform\School;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Tools for the billing team to compare local records with the provider. There is deliberately no way to mark a payment
 * as paid by hand: "verify" asks the provider, and only a matching provider success is applied (through the same
 * verification and fulfilment path as webhooks).
 */
class ReconciliationService
{
    public function __construct(
        private readonly PaymentVerificationService $verification,
        private readonly PaymentGatewayManager $gateways,
        private readonly AuditLogger $audit,
    ) {}

    public function verify(User $actor, Payment $payment): Payment
    {
        Gate::forUser($actor)->authorize('reconcile', Payment::class);

        $before = $payment->status;
        $payment = $this->verification->verifyPayment($payment, 'admin');

        $this->audit->record('platform.payment.verified', $payment, [
            'payment' => $payment->reference, 'status_before' => $before->value, 'status_after' => $payment->status->value,
        ], School::query()->find($payment->school_id), $actor);

        return $payment;
    }

    /**
     * Looks a reference up at the provider and compares it with the local attempt (if any). Read-only.
     *
     * @return array<string, mixed>
     */
    public function lookup(User $actor, string $provider, string $reference): array
    {
        Gate::forUser($actor)->authorize('reconcile', Payment::class);

        try {
            $gateway = $this->gateways->get($provider);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['provider' => 'Unknown provider.']);
        }

        try {
            $transaction = $gateway->verify($reference);
        } catch (GatewayException $e) {
            throw ValidationException::withMessages(['reference' => $e->getMessage()]);
        }

        $attempt = PaymentAttempt::query()->withoutSchoolScope()->where('provider', $provider)->where('reference', $reference)->with('payment')->first();
        $payment = $attempt?->payment;

        $this->audit->record('platform.payment.provider_lookup', null, ['provider' => $provider, 'reference' => $reference], null, $actor);

        $checks = [];

        if ($transaction->found && $payment !== null) {
            $checks = [
                'amount' => $transaction->amount !== null && $transaction->amount->equals($payment->money()),
                'currency' => $transaction->amount?->currency === $payment->currency,
                'status' => ($transaction->status?->isPaid() ?? false) === ($attempt->status === PaymentAttemptStatus::Successful),
            ];
        }

        return [
            'provider' => $gateway->label(),
            'reference' => $reference,
            'found' => $transaction->found,
            'remote' => $transaction->found ? [
                'status' => $transaction->status?->value,
                'providerStatus' => $transaction->providerStatus,
                'amount' => $transaction->amount?->amount(),
                'currency' => $transaction->amount?->currency,
                'transactionId' => $transaction->transactionId,
                'method' => $transaction->method,
                'paidAt' => $transaction->paidAt?->toIso8601String(),
            ] : null,
            'local' => $attempt === null ? null : [
                'attempt' => $attempt->reference,
                'attemptStatus' => $attempt->status->value,
                'payment' => $payment?->reference,
                'paymentId' => $payment?->public_id,
                'paymentStatus' => $payment?->status->value,
                'amount' => $payment?->money()->amount(),
                'currency' => $payment?->currency,
            ],
            'checks' => $checks,
        ];
    }

    /** Closes a review once the billing team has dealt with it (e.g. refunded a duplicate). Money state is unchanged. */
    public function resolveReview(User $actor, Payment $payment, string $note): void
    {
        Gate::forUser($actor)->authorize('reconcile', Payment::class);

        if (! $payment->needsReview()) {
            throw ValidationException::withMessages(['note' => 'This payment is not waiting for review.']);
        }

        $reason = $payment->review_reason;
        $payment->forceFill(['review_status' => 'resolved', 'reviewed_at' => now(), 'reviewed_by' => $actor->getKey()])->save();

        $this->audit->record('platform.payment.review_resolved', $payment, [
            'payment' => $payment->reference, 'reason' => $reason, 'note' => mb_substr($note, 0, 500),
        ], School::query()->find($payment->school_id), $actor);
    }

    public function retryWebhook(User $actor, PaymentWebhookEvent $event): void
    {
        Gate::forUser($actor)->authorize('reconcile', Payment::class);

        if (! $event->signature_valid || ! in_array($event->status, [WebhookEventStatus::Failed, WebhookEventStatus::Unmatched], true)) {
            throw ValidationException::withMessages(['event' => 'Only failed or unmatched verified events can be processed again.']);
        }

        $event->forceFill(['status' => WebhookEventStatus::Received, 'error' => null])->save();
        ProcessPaymentWebhook::dispatch($event->getKey());

        $this->audit->record('platform.payment.webhook_retried', null, ['event' => $event->getKey(), 'provider' => $event->provider, 'type' => $event->event_type], null, $actor);
    }
}

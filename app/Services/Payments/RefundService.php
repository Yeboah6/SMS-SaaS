<?php

namespace App\Services\Payments;

use App\Enums\Payments\PaymentStatus;
use App\Enums\Payments\RefundStatus;
use App\Exceptions\Payments\GatewayException;
use App\Models\Payments\Payment;
use App\Models\Payments\Refund;
use App\Models\Platform\School;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Payments\Gateways\GatewayRefund;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Full and partial refunds through the provider that took the payment. Only one refund per payment can be open at a
 * time, the total can never exceed what was paid, and a refund is counted only once the provider reports it processed.
 * Refunds never change entitlements automatically: the billing team decides separately what happens to the service.
 */
class RefundService
{
    public function __construct(
        private readonly PaymentGatewayManager $gateways,
        private readonly PaymentReferenceGenerator $references,
        private readonly PaymentNotifier $notifier,
        private readonly AuditLogger $audit,
    ) {}

    public function request(User $actor, Payment $payment, string $amount, string $reason): Refund
    {
        Gate::forUser($actor)->authorize('refund', $payment);

        $gateway = $this->gateways->get((string) $payment->provider);

        if (! $gateway->supportsRefunds() || ! $gateway->isConfigured()) {
            throw ValidationException::withMessages(['amount' => 'Refunds are not available for this provider.']);
        }

        try {
            $money = Money::of($amount, $payment->currency);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['amount' => 'Enter a valid amount.']);
        }

        try {
            $refund = DB::transaction(function () use ($actor, $payment, $money, $reason, $gateway) {
                $payment = Payment::query()->forSchool($payment->school_id)->lockForUpdate()->findOrFail($payment->getKey());

                if (! in_array($payment->status, [PaymentStatus::Successful, PaymentStatus::PartiallyRefunded], true)) {
                    throw ValidationException::withMessages(['amount' => 'Only a confirmed payment can be refunded.']);
                }

                if (! $money->isPositive() || $money->isGreaterThan($payment->refundable())) {
                    throw ValidationException::withMessages(['amount' => 'The amount must be more than zero and at most '.$payment->refundable().'.']);
                }

                if (! $money->equals($payment->refundable()) && ! $gateway->supportsPartialRefunds()) {
                    throw ValidationException::withMessages(['amount' => $gateway->label().' only supports full refunds.']);
                }

                $refund = (new Refund)->forceFill([
                    'reference' => $this->references->refund(),
                    'school_id' => $payment->school_id,
                    'payment_id' => $payment->getKey(),
                    'provider' => $payment->provider,
                    'currency' => $money->currency,
                    'amount' => $money->amount(),
                    'status' => RefundStatus::Pending,
                    'reason' => mb_substr($reason, 0, 500),
                    'requested_by' => $actor->getKey(),
                    'open_payment_id' => $payment->getKey(),
                ]);
                $refund->save();

                return $refund;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['amount' => 'A refund for this payment is already in progress.']);
        }

        $school = School::query()->find($payment->school_id);
        $this->audit->record('platform.payment.refund_requested', $refund, [
            'refund' => $refund->reference, 'payment' => $payment->reference, 'amount' => $refund->amount, 'currency' => $refund->currency, 'reason' => $refund->reason,
        ], $school, $actor);

        try {
            $result = $gateway->refund((string) $payment->provider_reference, $payment->provider_transaction_id, $money, $reason);
        } catch (GatewayException $e) {
            if ($e->kind === GatewayException::UNCERTAIN) {
                // The provider may have accepted it: keep it open (no second refund possible) until it is confirmed.
                $refund->forceFill(['status' => RefundStatus::Processing, 'failure_reason' => 'Waiting for the provider to confirm.', 'last_checked_at' => now()])->save();

                return $refund;
            }

            $this->fail($refund, $e->getMessage());

            return $refund->refresh();
        }

        $refund->forceFill(['provider_refund_reference' => $result->providerReference, 'last_checked_at' => now()])->save();
        $this->apply($refund, $result);

        return $refund->refresh();
    }

    /** Asks the provider for the current state of an open refund. */
    public function refresh(Refund $refund, string $source = 'manual'): Refund
    {
        if (! $refund->status->isOpen() || $refund->provider_refund_reference === null) {
            return $refund;
        }

        try {
            $result = $this->gateways->get($refund->provider)->refundStatus($refund->provider_refund_reference);
        } catch (GatewayException) {
            $refund->forceFill(['last_checked_at' => now()])->save();

            return $refund;
        }

        $refund->forceFill(['last_checked_at' => now()])->save();
        $this->apply($refund, $result);

        return $refund->refresh();
    }

    private function apply(Refund $refund, GatewayRefund $result): void
    {
        match ($result->status) {
            RefundStatus::Processed => $this->processed($refund),
            RefundStatus::Failed => $this->fail($refund, $result->message ?: 'The provider could not process the refund.'),
            default => $refund->status === RefundStatus::Pending ? $refund->forceFill(['status' => RefundStatus::Processing])->save() : null,
        };
    }

    private function processed(Refund $refund): void
    {
        $done = DB::transaction(function () use ($refund) {
            $payment = Payment::query()->forSchool($refund->school_id)->lockForUpdate()->findOrFail($refund->payment_id);
            $refund = Refund::query()->forSchool($refund->school_id)->lockForUpdate()->findOrFail($refund->getKey());

            if ($refund->status === RefundStatus::Processed) {
                return null;
            }

            $refunded = Money::of($payment->refunded_amount, $payment->currency)->plus(Money::of($refund->amount, $refund->currency));
            $refund->forceFill(['status' => RefundStatus::Processed, 'processed_at' => now(), 'open_payment_id' => null, 'failure_reason' => null])->save();
            $payment->forceFill([
                'refunded_amount' => $refunded->amount(),
                'status' => $refunded->equals($payment->money()) || $refunded->isGreaterThan($payment->money()) ? PaymentStatus::Refunded : PaymentStatus::PartiallyRefunded,
            ])->save();

            return $payment;
        });

        if ($done !== null) {
            $this->audit->record('platform.payment.refund_processed', $refund, [
                'refund' => $refund->reference, 'payment' => $done->reference, 'amount' => $refund->amount, 'currency' => $refund->currency,
            ], School::query()->find($refund->school_id));
            $this->notifier->send($refund->school_id, 'refund_processed', 'Refund processed', "A refund of {$refund->currency} {$refund->amount} for payment {$done->reference} was processed.");
        }
    }

    private function fail(Refund $refund, string $reason): void
    {
        $changed = Refund::query()->forSchool($refund->school_id)->whereKey($refund->getKey())
            ->whereIn('status', [RefundStatus::Pending->value, RefundStatus::Processing->value])
            ->update(['status' => RefundStatus::Failed->value, 'failure_reason' => mb_substr($reason, 0, 250), 'open_payment_id' => null, 'updated_at' => now()]);

        if ($changed === 1) {
            $this->audit->record('platform.payment.refund_failed', $refund, ['refund' => $refund->reference, 'reason' => mb_substr($reason, 0, 250)], School::query()->find($refund->school_id));
            $this->notifier->send($refund->school_id, 'refund_failed', 'Refund failed', "Refund {$refund->reference} could not be processed: {$reason}", true, false);
        }
    }
}

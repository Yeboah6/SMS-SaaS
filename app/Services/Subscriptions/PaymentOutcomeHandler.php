<?php

namespace App\Services\Subscriptions;

use App\Contracts\Subscriptions\PaymentOutcomeReceiver;
use App\Enums\Subscriptions\BillingActionStatus;
use App\Enums\Subscriptions\BillingActionType;
use App\Enums\Subscriptions\SubscriptionChangeStatus;
use App\Enums\Subscriptions\SubscriptionEventType;
use App\Exceptions\Subscriptions\PaymentOutcomeRejected;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Models\Subscriptions\SubscriptionChange;
use App\Services\Audit\AuditLogger;
use App\Services\Subscriptions\Payments\FailedPayment;
use App\Services\Subscriptions\Payments\VerifiedPayment;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Applies verified payment outcomes to the subscription engine. Called by the payment layer only (Phase 7); there is no
 * route to it. Idempotent: a repeated success for the same provider reference returns the paid action unchanged, a
 * repeated failure event is ignored.
 */
class PaymentOutcomeHandler implements PaymentOutcomeReceiver
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly SubscriptionEngine $engine,
        private readonly SubscriptionHistory $history,
        private readonly AuditLogger $audit,
    ) {}

    public function paymentSucceeded(VerifiedPayment $payment): SubscriptionBillingAction
    {
        return $this->context->runAsPlatform(function () use ($payment) {
            $action = DB::transaction(function () use ($payment) {
                [$subscription, $action] = $this->lock($payment->billingActionReference);

                if ($action->status === BillingActionStatus::Paid) {
                    if ($action->payment_reference === $payment->providerReference) {
                        return $action;
                    }

                    throw PaymentOutcomeRejected::alreadyPaid($action->reference);
                }

                if ($action->status !== BillingActionStatus::Pending || ($action->expires_at !== null && $action->expires_at->isPast())) {
                    throw PaymentOutcomeRejected::notPayable($action->reference, $action->status->value);
                }

                if (! $payment->amount->equals($action->money())) {
                    throw PaymentOutcomeRejected::amountMismatch($action->reference, (string) $action->money(), (string) $payment->amount);
                }

                if (SubscriptionBillingAction::query()->withoutSchoolScope()->where('payment_reference', $payment->providerReference)->exists()) {
                    throw PaymentOutcomeRejected::alreadyPaid($action->reference);
                }

                $action->forceFill([
                    'status' => BillingActionStatus::Paid,
                    'paid_at' => $payment->paidAt,
                    'payment_provider' => $payment->provider,
                    'payment_reference' => $payment->providerReference,
                ])->save();

                $this->context->runAs($subscription->school, fn () => $this->apply($subscription, $action));

                return $action;
            });

            $this->audit->record('platform.subscription.payment_confirmed', $action, [
                'reference' => $action->reference, 'type' => $action->type->value, 'amount' => $action->amount, 'currency' => $action->currency, 'provider' => $payment->provider,
            ], $action->school()->first());
            Log::info('subscriptions.payment_confirmed', ['billing_action' => $action->reference, 'type' => $action->type->value]);

            return $action;
        });
    }

    public function paymentFailed(FailedPayment $failure): SubscriptionBillingAction
    {
        return $this->context->runAsPlatform(function () use ($failure) {
            $key = "payment_failed:{$failure->provider}:{$failure->providerEventId}";

            $action = DB::transaction(function () use ($failure, $key) {
                [$subscription, $action] = $this->lock($failure->billingActionReference);

                if ($this->history->seen($key) || $action->status !== BillingActionStatus::Pending) {
                    return $action;
                }

                $action->forceFill([
                    'failure_count' => $action->failure_count + 1,
                    'last_failed_at' => $failure->failedAt,
                    'last_failure_reason' => mb_substr($failure->reason, 0, 250),
                ])->save();

                $this->context->runAs($subscription->school, function () use ($subscription, $action, $failure, $key): void {
                    $this->history->record($subscription, SubscriptionEventType::PaymentFailed, [
                        'billing_action' => $action->reference, 'type' => $action->type->value, 'provider' => $failure->provider, 'reason' => mb_substr($failure->reason, 0, 250),
                    ], idempotencyKey: $key);

                    if ($action->type === BillingActionType::Renewal) {
                        $this->engine->renewalFailed($subscription, $action, $failure->reason);
                        app(SubscriptionNotifier::class)->send($subscription, 'renewal_failed', 'Renewal payment failed', "The payment for {$action->reference} failed.", true);
                    }
                });

                return $action;
            });

            $this->audit->record('platform.subscription.payment_failed', $action, ['reference' => $action->reference, 'type' => $action->type->value, 'provider' => $failure->provider], $action->school()->first());

            return $action;
        });
    }

    private function apply(SchoolSubscription $subscription, SubscriptionBillingAction $action): void
    {
        match ($action->type) {
            BillingActionType::NewSubscription, BillingActionType::Reactivation => $this->engine->activate($subscription, $action),
            BillingActionType::Renewal => $this->engine->renewalPaid($subscription, $action),
            BillingActionType::AddonPurchase => $this->engine->activateAddons($subscription, $action),
            BillingActionType::Upgrade => $this->upgrade($subscription, $action),
        };
    }

    private function upgrade(SchoolSubscription $subscription, SubscriptionBillingAction $action): void
    {
        $change = SubscriptionChange::query()->forSchool($subscription->school_id)->whereKey($action->payload['change_id'] ?? 0)->lockForUpdate()->first();

        if ($change === null || $change->status !== SubscriptionChangeStatus::PendingPayment
            || ($change->proration['period_end'] ?? null) !== $subscription->current_period_end?->toIso8601String()) {
            throw PaymentOutcomeRejected::notPayable($action->reference, 'out of date');
        }

        $this->engine->applyUpgrade($subscription, $change, null, $action);
    }

    /**
     * @return array{0: SchoolSubscription, 1: SubscriptionBillingAction}
     */
    private function lock(string $reference): array
    {
        $found = SubscriptionBillingAction::query()->withoutSchoolScope()->where('reference', $reference)->first()
            ?? throw PaymentOutcomeRejected::unknown($reference);

        // Lock order matches user requests: subscription first, then the action.
        $subscription = SchoolSubscription::query()->withoutSchoolScope()->whereKey($found->school_subscription_id)->with('school')->lockForUpdate()->firstOrFail();
        $action = SubscriptionBillingAction::query()->withoutSchoolScope()->whereKey($found->getKey())->lockForUpdate()->firstOrFail();

        return [$subscription, $action];
    }
}

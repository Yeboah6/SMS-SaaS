<?php

namespace App\Services\Subscriptions;

use App\Enums\Subscriptions\AddonType;
use App\Enums\Subscriptions\BillingActionStatus;
use App\Enums\Subscriptions\BillingActionType;
use App\Enums\Subscriptions\BillingFrequency;
use App\Enums\Subscriptions\FulfilmentStatus;
use App\Enums\Subscriptions\SmsTransactionType;
use App\Enums\Subscriptions\SubscriptionAddonStatus;
use App\Enums\Subscriptions\SubscriptionChangeStatus;
use App\Enums\Subscriptions\SubscriptionChangeType;
use App\Enums\Subscriptions\SubscriptionEventType;
use App\Enums\Subscriptions\SubscriptionStatus;
use App\Exceptions\Subscriptions\PaymentOutcomeRejected;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionAddon;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Models\Subscriptions\SubscriptionChange;
use App\Models\Subscriptions\SubscriptionPeriod;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * State changes driven by the system: verified payment outcomes and scheduled processing. Callers must hold the
 * subscription row lock inside a database transaction (SubscriptionLocks::run). Every method re-checks the current
 * state, so running it twice has no further effect.
 */
class SubscriptionEngine
{
    public function __construct(
        private readonly BillingActionService $billing,
        private readonly SubscriptionHistory $history,
        private readonly SubscriptionNotifier $notifier,
        private readonly CapacityService $capacity,
        private readonly SmsWalletService $sms,
    ) {}

    public function transition(SchoolSubscription $subscription, SubscriptionStatus $to): SubscriptionStatus
    {
        $from = $subscription->status;

        if ($from !== $to && ! $from->canTransitionTo($to)) {
            throw ValidationException::withMessages(['status' => "A subscription cannot move from {$from->label()} to {$to->label()}."]);
        }

        $subscription->status = $to;

        return $from;
    }

    // ---------------------------------------------------------------- payments

    /** First payment of a new subscription, a trial conversion or a reactivation. */
    public function activate(SchoolSubscription $subscription, SubscriptionBillingAction $action): void
    {
        $payload = $action->payload;
        $plan = SubscriptionPlan::query()->with('features')->findOrFail($payload['plan_id']);
        $frequency = BillingFrequency::from($payload['billing_frequency']);
        $from = $subscription->status;
        $underlying = $from === SubscriptionStatus::Suspended ? $subscription->status_before_suspension : $from;

        if (in_array($underlying, [SubscriptionStatus::Active, SubscriptionStatus::PastDue, SubscriptionStatus::GracePeriod], true)) {
            throw PaymentOutcomeRejected::notPayable($action->reference, 'for a subscription that is already running');
        }

        $start = CarbonImmutable::now();
        $end = $frequency->periodEnd($start);
        $terms = $payload['terms'] ?? [];
        $fromPlan = $subscription->subscription_plan_id;

        $subscription->forceFill([
            'subscription_plan_id' => $plan->getKey(),
            'billing_frequency' => $frequency,
            'price_amount' => $payload['plan_amount'] ?? $action->amount,
            'price_id' => $payload['price_id'] ?? null,
            'plan_snapshot' => $plan->snapshot(),
            'current_period_start' => $start,
            'current_period_end' => $end,
            'activated_at' => $subscription->activated_at ?? $start,
            'past_due_at' => null,
            'grace_ends_at' => null,
            'cancel_at_period_end' => false,
            'cancellation_requested_at' => null,
            'cancellation_reason' => null,
        ]);

        if (array_key_exists('price', $terms)) {
            $subscription->price_override = $terms['price'];
        }
        foreach (['student_capacity' => 'student_capacity_override', 'sms_allowance' => 'sms_allowance_override', 'storage_quota_mb' => 'storage_quota_override_mb'] as $key => $column) {
            if (array_key_exists($key, $terms)) {
                $subscription->{$column} = $terms[$key];
            }
        }

        if ($from === SubscriptionStatus::Suspended) {
            $subscription->status_before_suspension = SubscriptionStatus::Active;
        } else {
            $this->transition($subscription, SubscriptionStatus::Active);
        }

        $subscription->save();
        $this->period($subscription, $plan, $frequency, $start, $end, (string) ($payload['plan_amount'] ?? $action->amount), $action);
        $this->cancelOpenChanges($subscription, 'Subscription activated');

        $reactivated = $action->type === BillingActionType::Reactivation;
        $this->history->record($subscription, $reactivated ? SubscriptionEventType::Reactivated : SubscriptionEventType::Activated, [
            'billing_action' => $action->reference, 'amount' => $action->amount, 'currency' => $action->currency,
            'billing_frequency' => $frequency->value, 'period_end' => $end->toIso8601String(),
        ], null, $from, $subscription->status, $fromPlan, $plan->getKey());

        $this->notifier->send($subscription, $reactivated ? 'reactivated' : 'activated', $reactivated ? 'Subscription reactivated' : 'Subscription activated',
            "The {$plan->name} plan is active until {$end->toFormattedDayDateString()}.");
    }

    /** A renewal was paid: roll over now if the period has ended, otherwise clear a failure and wait for the period end. */
    public function renewalPaid(SchoolSubscription $subscription, SubscriptionBillingAction $action): void
    {
        if ($subscription->current_period_end !== null && $subscription->current_period_end->getTimestamp() <= now()->getTimestamp()) {
            $this->rollover($subscription);

            return;
        }

        if ($subscription->status === SubscriptionStatus::PastDue) {
            $from = $this->transition($subscription, SubscriptionStatus::Active);
            $subscription->forceFill(['past_due_at' => null, 'grace_ends_at' => null])->save();
            $this->history->record($subscription, SubscriptionEventType::Activated, ['reason' => 'renewal_paid', 'billing_action' => $action->reference], null, $from, SubscriptionStatus::Active);
        }
    }

    /** A renewal payment failed: past due, and the seven-day grace period starts (once per renewal: repeated failures never extend it). */
    public function renewalFailed(SchoolSubscription $subscription, SubscriptionBillingAction $action, string $reason): void
    {
        if (! in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::PastDue, SubscriptionStatus::GracePeriod], true)) {
            return;
        }

        $startedGrace = $subscription->grace_ends_at === null;

        if ($startedGrace) {
            $base = CarbonImmutable::now()->max(CarbonImmutable::instance($subscription->current_period_end ?? now()));
            $subscription->grace_ends_at = $base->addDays((int) config('subscriptions.grace.days'));
        }

        $from = $subscription->status;

        if ($from === SubscriptionStatus::Active) {
            $this->transition($subscription, SubscriptionStatus::PastDue);
            $subscription->past_due_at = now();
        }

        $subscription->save();

        if ($startedGrace) {
            $this->history->record($subscription, SubscriptionEventType::GraceStarted, ['grace_ends_at' => $subscription->grace_ends_at->toIso8601String(), 'billing_action' => $action->reference], null, $from, $subscription->status);
            $this->notifier->send($subscription, 'grace_started', 'Grace period started', "The renewal payment failed ({$reason}). Access continues until {$subscription->grace_ends_at->toFormattedDayDateString()}.", true);
        }
    }

    public function applyUpgrade(SchoolSubscription $subscription, SubscriptionChange $change, ?User $actor = null, ?SubscriptionBillingAction $action = null): void
    {
        if ($change->status !== SubscriptionChangeStatus::PendingPayment || $change->type !== SubscriptionChangeType::Upgrade) {
            throw new LogicException('Only a pending upgrade can be applied.');
        }

        $plan = SubscriptionPlan::query()->with('features')->findOrFail($change->to_plan_id);
        $proration = $change->proration ?? [];
        $fromPlan = $subscription->subscription_plan_id;

        $subscription->forceFill([
            'subscription_plan_id' => $plan->getKey(),
            'plan_snapshot' => $plan->snapshot(),
            'price_amount' => $proration['new_price'] ?? $subscription->price_amount,
            'price_id' => $proration['new_price_id'] ?? null,
        ]);
        foreach (($proration['terms'] ?? []) as $key => $value) {
            $column = ['price' => 'price_override', 'student_capacity' => 'student_capacity_override', 'sms_allowance' => 'sms_allowance_override', 'storage_quota_mb' => 'storage_quota_override_mb'][$key] ?? null;
            if ($column !== null) {
                $subscription->{$column} = $value;
            }
        }
        $subscription->save();

        $change->forceFill(['status' => SubscriptionChangeStatus::Applied, 'applied_at' => now()])->save();

        $this->history->record($subscription, SubscriptionEventType::Upgraded, [
            'change' => $change->public_id, 'billing_action' => $action?->reference, 'amount' => $change->prorated_amount,
        ], $actor, $subscription->status, $subscription->status, $fromPlan, $plan->getKey());

        $this->refreshRenewal($subscription, 'Plan upgraded');
        $this->notifier->send($subscription, 'upgraded', 'Upgrade completed', "The subscription is now on the {$plan->name} plan.");
    }

    public function activateAddons(SchoolSubscription $subscription, SubscriptionBillingAction $action): void
    {
        $addons = SubscriptionAddon::query()->forSchool($subscription->school_id)->where('billing_action_id', $action->getKey())->lockForUpdate()->get();

        foreach ($addons as $addon) {
            if ($addon->status !== SubscriptionAddonStatus::PendingPayment) {
                continue;
            }

            $addon->forceFill([
                'status' => $addon->type->isRecurring() || $addon->type->isService() ? SubscriptionAddonStatus::Active : SubscriptionAddonStatus::Expired,
                'activated_at' => now(),
                'fulfilment_status' => $addon->type->isService() ? FulfilmentStatus::Pending : FulfilmentStatus::NotApplicable,
            ])->save();

            if ($addon->type === AddonType::SmsCredits) {
                // One-time credits: they move into the wallet; the reference makes the credit happen once.
                $this->sms->credit($subscription->loadMissing('school')->school, SmsTransactionType::TopUp, (int) $addon->units, [
                    'subscription_addon_id' => $addon->getKey(),
                    'school_subscription_id' => $subscription->getKey(),
                    'reference' => 'topup:'.$action->reference.':'.$addon->public_id,
                    'description' => "SMS top-up {$addon->addon_snapshot['name']} x {$addon->quantity}",
                ]);
            }

            $this->history->record($subscription, SubscriptionEventType::AddonPurchased, [
                'addon' => $addon->addon_snapshot['code'] ?? null, 'type' => $addon->type->value, 'quantity' => $addon->quantity, 'units' => $addon->units,
                'amount' => $addon->amount, 'billing_action' => $action->reference,
            ]);

            if ($addon->type === AddonType::StudentCapacity) {
                $this->history->record($subscription, SubscriptionEventType::CapacityChanged, ['added_places' => $addon->units, 'subscription_addon' => $addon->public_id]);
            }

            $this->notifier->send($subscription, 'addon_purchased', 'Add-on purchased', "{$addon->addon_snapshot['name']} x {$addon->quantity} is now active.");
        }

        if ($addons->contains(fn (SubscriptionAddon $a) => $a->type->isRecurring())) {
            $this->refreshRenewal($subscription, 'Recurring add-on purchased');
        }
    }

    // ---------------------------------------------------------------- renewals

    /** Pending or paid renewal action for the period that ends at current_period_end. */
    public function renewalFor(SchoolSubscription $subscription): ?SubscriptionBillingAction
    {
        if ($subscription->current_period_end === null) {
            return null;
        }

        $end = $subscription->current_period_end->getTimestamp();

        return SubscriptionBillingAction::query()->forSchool($subscription->school_id)
            ->where('school_subscription_id', $subscription->getKey())->where('type', BillingActionType::Renewal->value)
            ->whereIn('status', [BillingActionStatus::Pending->value, BillingActionStatus::Paid->value])
            ->latest('id')->get()->first(fn (SubscriptionBillingAction $a): bool => (int) ($a->payload['for_period_end'] ?? 0) === $end);
    }

    /**
     * Raises the renewal amount for the next period once the renewal window opens. Applies the capacity rule for a
     * scheduled downgrade: the downgrade is billed only when the active students fit the target plan.
     */
    public function openRenewal(SchoolSubscription $subscription): ?SubscriptionBillingAction
    {
        if (! in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::PastDue], true)
            || $subscription->cancel_at_period_end || $subscription->current_period_end === null || $subscription->billing_frequency === null) {
            return null;
        }

        $periodEnd = CarbonImmutable::instance($subscription->current_period_end);

        if ($periodEnd->subDays((int) config('subscriptions.billing.renewal_lead_days'))->isAfter(now())) {
            return null;
        }

        if ($existing = $this->renewalFor($subscription)) {
            return $existing;
        }

        $plan = $subscription->plan()->firstOrFail();
        $downgrade = SubscriptionChange::query()->forSchool($subscription->school_id)->where('school_subscription_id', $subscription->getKey())
            ->where('type', SubscriptionChangeType::Downgrade->value)->where('status', SubscriptionChangeStatus::Scheduled->value)->first();

        if ($downgrade !== null) {
            $target = SubscriptionPlan::query()->findOrFail($downgrade->to_plan_id);

            if ($this->capacity->fits($subscription->loadMissing('school')->school, $this->capacity->permittedOn($subscription, $target))) {
                $plan = $target;
            } else {
                $this->blockDowngrade($subscription, $downgrade, $periodEnd);
                $downgrade = null;
            }
        }

        try {
            $renewal = $this->billing->renewalAmount($subscription, $plan, $subscription->billing_frequency);
        } catch (ValidationException $e) {
            Log::warning('subscriptions.renewal_price_missing', ['subscription' => $subscription->public_id, 'plan' => $plan->code]);
            $this->history->record($subscription, SubscriptionEventType::RenewalDue, ['error' => 'price_not_configured', 'plan' => $plan->code],
                idempotencyKey: "renewal_price_missing:{$subscription->getKey()}:{$periodEnd->getTimestamp()}");

            return null;
        }

        $nextEnd = $subscription->billing_frequency->periodEnd($periodEnd);
        $action = $this->billing->create($subscription, BillingActionType::Renewal, $renewal['amount'],
            "{$plan->name} renewal ({$subscription->billing_frequency->label()}) {$periodEnd->toDateString()} to {$nextEnd->toDateString()}", [
                'for_period_end' => $periodEnd->getTimestamp(),
                'period_start' => $periodEnd->toIso8601String(),
                'period_end' => $nextEnd->toIso8601String(),
                'plan_id' => $plan->getKey(),
                'billing_frequency' => $subscription->billing_frequency->value,
                'price_id' => $renewal['plan']['price']?->getKey(),
                'plan_amount' => $renewal['plan']['money']->amount(),
                'addons' => $renewal['addons'],
                'downgrade_change_id' => $downgrade?->getKey(),
            ], dueAt: $periodEnd);

        if ($this->history->record($subscription, SubscriptionEventType::RenewalDue, ['billing_action' => $action->reference, 'amount' => $action->amount, 'due_at' => $periodEnd->toIso8601String()],
            idempotencyKey: "renewal_due:{$subscription->getKey()}:{$periodEnd->getTimestamp()}")) {
            $this->notifier->send($subscription, 'renewal_due', 'Renewal approaching', "{$action->currency} {$action->amount} is due on {$periodEnd->toFormattedDayDateString()} to renew the {$plan->name} plan.");
        }

        return $action;
    }

    /** Re-quotes a pending (unpaid) renewal after the plan, add-ons or scheduled change moved. */
    public function refreshRenewal(SchoolSubscription $subscription, string $reason): void
    {
        $pending = $this->renewalFor($subscription);

        if ($pending === null || $pending->status !== BillingActionStatus::Pending) {
            return;
        }

        $this->billing->cancel($pending, "Re-quoted: {$reason}");
        $this->openRenewal($subscription);
    }

    /**
     * End of the paid period: cancel if requested, roll into the next period if the renewal is paid, otherwise enter the
     * grace period. Safe to call repeatedly.
     */
    public function rollover(SchoolSubscription $subscription): ?string
    {
        if (! in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::PastDue, SubscriptionStatus::GracePeriod], true)
            || $subscription->current_period_end === null || $subscription->current_period_end->getTimestamp() > now()->getTimestamp()) {
            return null;
        }

        $periodEnd = CarbonImmutable::instance($subscription->current_period_end);

        if ($subscription->cancel_at_period_end) {
            $this->end($subscription, SubscriptionStatus::Cancelled, 'Subscription cancelled at period end');

            return 'cancelled';
        }

        $renewal = $this->renewalFor($subscription);

        if ($renewal?->status === BillingActionStatus::Paid) {
            $this->renew($subscription, $renewal, $periodEnd);

            return 'renewed';
        }

        $this->cancelOpenChanges($subscription, 'Billing period ended before payment', [SubscriptionChangeType::Upgrade]);

        if ($subscription->status === SubscriptionStatus::GracePeriod) {
            return null;
        }

        $startedGrace = $subscription->grace_ends_at === null;
        $subscription->grace_ends_at ??= $periodEnd->addDays((int) config('subscriptions.grace.days'));
        $from = $this->transition($subscription, SubscriptionStatus::GracePeriod);
        $subscription->save();

        $this->history->record($subscription, $startedGrace ? SubscriptionEventType::GraceStarted : SubscriptionEventType::RenewalDue, [
            'reason' => 'period_ended_unpaid', 'grace_ends_at' => $subscription->grace_ends_at->toIso8601String(),
        ], null, $from, SubscriptionStatus::GracePeriod);

        if ($startedGrace) {
            $this->notifier->send($subscription, 'grace_started', 'Grace period started', "The renewal has not been paid. Access continues until {$subscription->grace_ends_at->toFormattedDayDateString()}.", true);
        }

        return 'grace_period';
    }

    private function renew(SchoolSubscription $subscription, SubscriptionBillingAction $renewal, CarbonImmutable $periodEnd): void
    {
        $payload = $renewal->payload;
        $plan = SubscriptionPlan::query()->with('features')->findOrFail($payload['plan_id']);
        $frequency = BillingFrequency::from($payload['billing_frequency']);
        $nextEnd = $frequency->periodEnd($periodEnd);
        $fromPlan = $subscription->subscription_plan_id;
        $from = $subscription->status;

        if (! empty($payload['downgrade_change_id'])) {
            $change = SubscriptionChange::query()->forSchool($subscription->school_id)->whereKey($payload['downgrade_change_id'])->first();

            if ($change?->status === SubscriptionChangeStatus::Scheduled) {
                $change->forceFill(['status' => SubscriptionChangeStatus::Applied, 'applied_at' => now()])->save();
                $this->history->record($subscription, SubscriptionEventType::Downgraded, ['change' => $change->public_id], null, $from, SubscriptionStatus::Active, $fromPlan, $plan->getKey());
            }
        }

        $subscription->forceFill([
            'subscription_plan_id' => $plan->getKey(),
            'plan_snapshot' => $plan->snapshot(),
            'price_amount' => $payload['plan_amount'],
            'price_id' => $payload['price_id'] ?? null,
            'current_period_start' => $periodEnd,
            'current_period_end' => $nextEnd,
            'past_due_at' => null,
            'grace_ends_at' => null,
        ]);
        $this->transition($subscription, SubscriptionStatus::Active);
        $subscription->save();

        $this->period($subscription, $plan, $frequency, $periodEnd, $nextEnd, (string) $payload['plan_amount'], $renewal);
        $this->cancelOpenChanges($subscription, 'Billing period renewed', [SubscriptionChangeType::Upgrade]);

        $this->history->record($subscription, SubscriptionEventType::Renewed, [
            'billing_action' => $renewal->reference, 'period_start' => $periodEnd->toIso8601String(), 'period_end' => $nextEnd->toIso8601String(),
        ], null, $from, SubscriptionStatus::Active, $fromPlan, $plan->getKey(), "renewed:{$subscription->getKey()}:{$periodEnd->getTimestamp()}");
    }

    private function blockDowngrade(SchoolSubscription $subscription, SubscriptionChange $downgrade, CarbonImmutable $periodEnd): void
    {
        $reason = 'Active students exceed the capacity of the target plan. Reduce active enrolments or buy additional capacity.';
        $downgrade->forceFill(['blocked_reason' => $reason, 'last_blocked_at' => now()])->save();

        if ($this->history->record($subscription, SubscriptionEventType::DowngradeBlocked, ['change' => $downgrade->public_id, 'reason' => $reason],
            idempotencyKey: "downgrade_blocked:{$downgrade->getKey()}:{$periodEnd->getTimestamp()}")) {
            $this->notifier->send($subscription, 'downgrade_blocked', 'Downgrade postponed', $reason.' The current plan renews instead.');
        }
    }

    // ---------------------------------------------------------------- expiry

    public function expireTrial(SchoolSubscription $subscription): bool
    {
        if ($subscription->status !== SubscriptionStatus::Trial || $subscription->trial_ends_at === null || $subscription->trial_ends_at->isAfter(now())) {
            return false;
        }

        $from = $this->transition($subscription, SubscriptionStatus::Expired);
        $subscription->forceFill(['expired_at' => now()])->save();
        $this->history->record($subscription, SubscriptionEventType::TrialExpired, ['trial_ends_at' => $subscription->trial_ends_at->toIso8601String()], null, $from, SubscriptionStatus::Expired);
        $this->notifier->send($subscription, 'trial_expired', 'Trial expired', 'The free trial has ended. Subscribe to a plan to continue. All school data is kept.');

        return true;
    }

    public function expireGrace(SchoolSubscription $subscription): bool
    {
        if (! in_array($subscription->status, [SubscriptionStatus::PastDue, SubscriptionStatus::GracePeriod], true)
            || $subscription->grace_ends_at === null || $subscription->grace_ends_at->isAfter(now())) {
            return false;
        }

        $this->end($subscription, SubscriptionStatus::Expired, 'Grace period ended without payment');

        return true;
    }

    /** Ends the subscription (cancelled or expired). No school data is touched. */
    public function end(SchoolSubscription $subscription, SubscriptionStatus $to, string $reason, ?User $actor = null): void
    {
        $from = $this->transition($subscription, $to);
        $subscription->forceFill($to === SubscriptionStatus::Cancelled ? ['cancelled_at' => now()] : ['expired_at' => now()])->save();

        $this->billing->cancelPending($subscription, [BillingActionType::Renewal, BillingActionType::Upgrade, BillingActionType::AddonPurchase], $reason);
        $this->cancelOpenChanges($subscription, $reason);
        $this->expireRecurringAddons($subscription);

        $this->history->record($subscription, $to === SubscriptionStatus::Cancelled ? SubscriptionEventType::Cancelled : SubscriptionEventType::Expired,
            ['reason' => $reason], $actor, $from, $to);
        $this->notifier->send($subscription, $to->value, $to === SubscriptionStatus::Cancelled ? 'Subscription cancelled' : 'Subscription expired',
            "{$reason}. All school data is kept and the subscription can be reactivated.");
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param  array<int, SubscriptionChangeType>|null  $types
     */
    public function cancelOpenChanges(SchoolSubscription $subscription, string $reason, ?array $types = null): void
    {
        $changes = SubscriptionChange::query()->forSchool($subscription->school_id)->where('school_subscription_id', $subscription->getKey())->open()
            ->when($types, fn ($q) => $q->whereIn('type', array_map(fn (SubscriptionChangeType $t) => $t->value, $types)))->get();

        foreach ($changes as $change) {
            $change->forceFill(['status' => SubscriptionChangeStatus::Cancelled, 'cancelled_at' => now(), 'blocked_reason' => $reason])->save();

            if ($change->billing_action_id) {
                $action = SubscriptionBillingAction::query()->forSchool($subscription->school_id)->find($change->billing_action_id);
                $action && $this->billing->cancel($action, $reason);
            }

            $this->history->record($subscription, SubscriptionEventType::ChangeCancelled, ['change' => $change->public_id, 'type' => $change->type->value, 'reason' => $reason]);
        }
    }

    private function expireRecurringAddons(SchoolSubscription $subscription): void
    {
        SubscriptionAddon::query()->forSchool($subscription->school_id)->where('school_subscription_id', $subscription->getKey())->active()
            ->whereIn('type', [AddonType::StudentCapacity->value, AddonType::Storage->value])
            ->update(['status' => SubscriptionAddonStatus::Expired->value, 'expires_at' => now()]);
    }

    public function period(SchoolSubscription $subscription, SubscriptionPlan $plan, ?BillingFrequency $frequency, CarbonImmutable $start, CarbonImmutable $end, ?string $amount, ?SubscriptionBillingAction $action, string $kind = 'paid'): void
    {
        if (SubscriptionPeriod::query()->forSchool($subscription->school_id)->where('school_subscription_id', $subscription->getKey())->where('starts_at', $start)->exists()) {
            return;
        }

        (new SubscriptionPeriod)->forceFill([
            'school_id' => $subscription->school_id,
            'school_subscription_id' => $subscription->getKey(),
            'subscription_plan_id' => $plan->getKey(),
            'kind' => $kind,
            'billing_frequency' => $frequency,
            'starts_at' => $start,
            'ends_at' => $end,
            'currency' => $subscription->currency,
            'amount' => $amount,
            'plan_snapshot' => $plan->snapshot(),
            'billing_action_id' => $action?->getKey(),
        ])->save();
    }
}

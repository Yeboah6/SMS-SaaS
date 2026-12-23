<?php

namespace App\Services\Subscriptions;

use App\Enums\Subscriptions\BillingActionType;
use App\Enums\Subscriptions\BillingFrequency;
use App\Enums\Subscriptions\SubscriptionChangeStatus;
use App\Enums\Subscriptions\SubscriptionChangeType;
use App\Enums\Subscriptions\SubscriptionEventType;
use App\Enums\Subscriptions\SubscriptionStatus;
use App\Models\Platform\School;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Models\Subscriptions\SubscriptionChange;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Tenancy\SchoolContext;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Subscription requests made by people: school managers on their own school, or platform administrators on any
 * school. Every method authorizes the actor itself (SchoolSubscriptionPolicy), so it is safe whoever calls it.
 * No method here ever marks anything as paid: paid states are reached only through PaymentOutcomeReceiver.
 */
class SubscriptionService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly SubscriptionLocks $locks,
        private readonly SubscriptionEngine $engine,
        private readonly BillingActionService $billing,
        private readonly PriceResolver $prices,
        private readonly PricingCalculator $calculator,
        private readonly CapacityService $capacity,
        private readonly SubscriptionHistory $history,
        private readonly SubscriptionNotifier $notifier,
        private readonly AuditLogger $audit,
    ) {}

    // ---------------------------------------------------------------- trial

    /**
     * Starts the free 14-day trial of a plan. A school gets one trial, ever: the subscription row is unique per school
     * and trial_started_at is never cleared, so new memberships or repeated requests cannot start another one.
     *
     * @param  array<string, mixed>  $terms  Enterprise terms (platform only)
     */
    public function startTrial(User $actor, School $school, SubscriptionPlan $plan, array $terms = []): SchoolSubscription
    {
        $this->authorize($actor, 'manage', $school);
        $terms = $this->validateTerms($actor, $plan, $terms, requireCapacity: true);
        $this->assertSelectable($actor, $plan);

        try {
            $subscription = $this->locks->run($school, function (?SchoolSubscription $existing) use ($actor, $school, $plan, $terms) {
                if ($existing !== null) {
                    throw ValidationException::withMessages(['plan' => $existing->hasUsedTrial()
                        ? 'This school has already used its free trial.'
                        : 'A free trial is only available to schools without a subscription history.']);
                }

                $start = CarbonImmutable::now();
                $end = $start->addDays((int) config('subscriptions.trial.days'));

                $subscription = (new SchoolSubscription)->forceFill([
                    'reference' => $this->reference(),
                    'school_id' => $school->getKey(),
                    'subscription_plan_id' => $plan->getKey(),
                    'status' => SubscriptionStatus::Trial,
                    'currency' => (string) config('subscriptions.currency'),
                    'plan_snapshot' => $plan->snapshot(),
                    'student_capacity_override' => $terms['student_capacity'] ?? null,
                    'sms_allowance_override' => $terms['sms_allowance'] ?? null,
                    'storage_quota_override_mb' => $terms['storage_quota_mb'] ?? null,
                    'price_override' => $terms['price'] ?? null,
                    'trial_started_at' => $start,
                    'trial_ends_at' => $end,
                    'created_by' => $actor->getKey(),
                ]);
                $subscription->save();

                $this->engine->period($subscription, $plan, null, $start, $end, null, null, 'trial');
                $this->history->record($subscription, SubscriptionEventType::Created, ['plan' => $plan->code], $actor, null, SubscriptionStatus::Trial, null, $plan->getKey());
                $this->history->record($subscription, SubscriptionEventType::TrialStarted, ['plan' => $plan->code, 'trial_ends_at' => $end->toIso8601String()], $actor);
                $this->notifier->send($subscription, 'trial_started', 'Trial started', "A {$plan->name} trial runs until {$end->toFormattedDayDateString()}.");

                return $subscription;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['plan' => 'This school has already used its free trial.']);
        }

        $this->record($actor, 'subscription.trial_started', $subscription, ['plan' => $plan->code, 'trial_ends_at' => $subscription->trial_ends_at->toIso8601String()], $school);

        return $subscription;
    }

    // ---------------------------------------------------------------- subscribe / convert / reactivate

    /**
     * Requests a paid subscription: a new one, a trial conversion, a change of an unpaid request, or a reactivation of
     * an expired or cancelled subscription. The amount is computed from configured prices and handed to the payment
     * layer; nothing becomes active until a verified payment confirmation arrives.
     *
     * @param  array<string, mixed>  $terms  Enterprise terms (platform only)
     */
    public function subscribe(User $actor, School $school, SubscriptionPlan $plan, BillingFrequency $frequency, array $terms = []): SubscriptionBillingAction
    {
        $this->authorize($actor, 'manage', $school);
        $this->assertSelectable($actor, $plan);
        $terms = $this->validateTerms($actor, $plan, $terms, requireCapacity: true);
        $price = $this->prices->requirePlan($plan, $frequency, $terms['price'] ?? null);

        $action = $this->locks->run($school, function (?SchoolSubscription $subscription) use ($actor, $school, $plan, $frequency, $terms, $price) {
            if ($subscription === null) {
                $subscription = (new SchoolSubscription)->forceFill([
                    'reference' => $this->reference(),
                    'school_id' => $school->getKey(),
                    'subscription_plan_id' => $plan->getKey(),
                    'status' => SubscriptionStatus::PendingPayment,
                    'billing_frequency' => $frequency,
                    'currency' => (string) config('subscriptions.currency'),
                    'plan_snapshot' => $plan->snapshot(),
                    'created_by' => $actor->getKey(),
                ]);
                $subscription->save();
                $subscription->setRelation('school', $school);
                $this->history->record($subscription, SubscriptionEventType::Created, ['plan' => $plan->code, 'billing_frequency' => $frequency->value], $actor, null, SubscriptionStatus::PendingPayment, null, $plan->getKey());
            }

            $status = $subscription->status;

            if (! in_array($status, [SubscriptionStatus::Trial, SubscriptionStatus::PendingPayment, SubscriptionStatus::Expired, SubscriptionStatus::Cancelled], true)) {
                throw ValidationException::withMessages(['plan' => match ($status) {
                    SubscriptionStatus::Suspended => 'This subscription is suspended. Contact support.',
                    default => 'This school already has a running subscription. Use an upgrade or a scheduled downgrade to change plan.',
                }]);
            }

            if (! $this->capacity->fits($school, $this->capacity->permittedOn($subscription, $plan, $terms['student_capacity'] ?? null))) {
                throw ValidationException::withMessages(['plan' => 'The school\'s active students exceed the capacity of this plan.']);
            }

            if ($status === SubscriptionStatus::PendingPayment) {
                $subscription->forceFill(['subscription_plan_id' => $plan->getKey(), 'billing_frequency' => $frequency, 'plan_snapshot' => $plan->snapshot()])->save();
            }

            $reactivation = $subscription->status->isEnded();
            $type = $reactivation ? BillingActionType::Reactivation : BillingActionType::NewSubscription;
            $this->billing->cancelPending($subscription, [BillingActionType::NewSubscription, BillingActionType::Reactivation], 'Replaced by a new request');

            $action = $this->billing->create($subscription, $type, $price['money'],
                "{$plan->name} plan, {$frequency->label()} subscription", [
                    'plan_id' => $plan->getKey(),
                    'billing_frequency' => $frequency->value,
                    'price_id' => $price['price']?->getKey(),
                    'plan_amount' => $price['money']->amount(),
                    'terms' => $terms,
                ], $actor);

            $this->history->record($subscription, $reactivation ? SubscriptionEventType::ReactivationRequested : SubscriptionEventType::PaymentRequested, [
                'billing_action' => $action->reference, 'plan' => $plan->code, 'billing_frequency' => $frequency->value, 'amount' => $action->amount,
            ], $actor);

            return $action;
        });

        $this->record($actor, $action->type === BillingActionType::Reactivation ? 'subscription.reactivation_requested' : 'subscription.payment_requested', $action, [
            'plan' => $plan->code, 'billing_frequency' => $frequency->value, 'amount' => $action->amount, 'currency' => $action->currency,
        ], $school);

        return $action;
    }

    // ---------------------------------------------------------------- upgrades and downgrades

    /**
     * Upgrades take effect immediately. During a trial the plan changes at once (no charge). On a paid subscription the
     * prorated difference for the rest of the period is quoted and the new plan applies when that payment is confirmed.
     *
     * @param  array<string, mixed>  $terms  Enterprise terms (platform only)
     */
    public function requestUpgrade(User $actor, School $school, SubscriptionPlan $plan, array $terms = []): SubscriptionChange
    {
        $this->authorize($actor, 'manage', $school);
        $this->assertSelectable($actor, $plan);
        $terms = $this->validateTerms($actor, $plan, $terms, requireCapacity: true);

        $change = $this->locks->run($school, function (?SchoolSubscription $subscription) use ($actor, $plan, $terms) {
            $subscription = $this->requireSubscription($subscription);
            $current = $subscription->plan()->firstOrFail();

            if ($plan->sort_order <= $current->sort_order || $plan->is($current)) {
                throw ValidationException::withMessages(['plan' => 'Choose a higher plan to upgrade. Lower plans are scheduled as downgrades.']);
            }

            if (! in_array($subscription->status, [SubscriptionStatus::Trial, SubscriptionStatus::Active], true) || $subscription->cancel_at_period_end) {
                throw ValidationException::withMessages(['plan' => 'Upgrades are available on trial and active subscriptions only.']);
            }

            $this->assertNoOpenChange($subscription);

            $change = (new SubscriptionChange)->forceFill([
                'school_id' => $subscription->school_id,
                'school_subscription_id' => $subscription->getKey(),
                'type' => SubscriptionChangeType::Upgrade,
                'status' => SubscriptionChangeStatus::PendingPayment,
                'from_plan_id' => $current->getKey(),
                'to_plan_id' => $plan->getKey(),
                'billing_frequency' => $subscription->billing_frequency,
                'effective_at' => now(),
                'currency' => $subscription->currency,
                'requested_by' => $actor->getKey(),
            ]);

            if ($subscription->status === SubscriptionStatus::Trial) {
                $change->forceFill(['prorated_amount' => '0.00', 'proration' => ['reason' => 'trial', 'terms' => $terms]])->save();
                $this->history->record($subscription, SubscriptionEventType::UpgradeRequested, ['change' => $change->public_id, 'to' => $plan->code, 'amount' => '0.00'], $actor);
                $this->engine->applyUpgrade($subscription, $change, $actor);

                return $change->refresh();
            }

            $newPrice = $this->prices->requirePlan($plan, $subscription->billing_frequency, $terms['price'] ?? null);
            $currentPrice = Money::of((string) $subscription->price_amount, $subscription->currency);
            $proration = $this->calculator->proration($currentPrice, $newPrice['money'], $subscription->current_period_start, $subscription->current_period_end, now());

            $change->forceFill([
                'prorated_amount' => $proration['amount']->amount(),
                'proration' => [
                    'current_price' => $currentPrice->amount(),
                    'new_price' => $newPrice['money']->amount(),
                    'new_price_id' => $newPrice['price']?->getKey(),
                    'difference' => $proration['difference'],
                    'remaining_fraction' => $proration['fraction'],
                    'remaining_seconds' => $proration['remaining_seconds'],
                    'period_seconds' => $proration['period_seconds'],
                    'period_end' => $subscription->current_period_end->toIso8601String(),
                    'rounding' => 'half-up to 2 decimals',
                    'terms' => $terms,
                ],
            ])->save();

            $this->history->record($subscription, SubscriptionEventType::UpgradeRequested, ['change' => $change->public_id, 'to' => $plan->code, 'amount' => $change->prorated_amount], $actor);

            if ($proration['amount']->isZero()) {
                $this->engine->applyUpgrade($subscription, $change, $actor);

                return $change->refresh();
            }

            $action = $this->billing->create($subscription, BillingActionType::Upgrade, $proration['amount'],
                "Upgrade to {$plan->name} for the rest of the current period", ['change_id' => $change->getKey(), 'to_plan_id' => $plan->getKey()],
                $actor, expiresAt: $subscription->current_period_end);
            $change->forceFill(['billing_action_id' => $action->getKey()])->save();
            $this->notifier->send($subscription, 'upgrade_requested', 'Upgrade requested', "Upgrade to {$plan->name}: {$action->currency} {$action->amount} is due. The new plan applies when payment is confirmed.");

            return $change;
        });

        $this->record($actor, 'subscription.upgrade_requested', $change, ['to' => $plan->code, 'amount' => $change->prorated_amount, 'status' => $change->status->value], $school);

        return $change;
    }

    /** Downgrades take effect at the next renewal, and only if the active students fit the target plan. */
    public function scheduleDowngrade(User $actor, School $school, SubscriptionPlan $plan): SubscriptionChange
    {
        $this->authorize($actor, 'manage', $school);
        $this->assertSelectable($actor, $plan);

        if ($plan->has_custom_capacity) {
            throw ValidationException::withMessages(['plan' => 'Custom plans are arranged with the platform team.']);
        }

        $change = $this->locks->run($school, function (?SchoolSubscription $subscription) use ($actor, $plan) {
            $subscription = $this->requireSubscription($subscription);
            $current = $subscription->plan()->firstOrFail();

            if ($plan->sort_order >= $current->sort_order) {
                throw ValidationException::withMessages(['plan' => 'Choose a lower plan to downgrade.']);
            }

            if ($subscription->status !== SubscriptionStatus::Active || $subscription->cancel_at_period_end) {
                throw ValidationException::withMessages(['plan' => 'Downgrades can be scheduled on active subscriptions only.']);
            }

            $this->assertNoOpenChange($subscription);
            $this->prices->requirePlan($plan, $subscription->billing_frequency);

            $fits = $this->capacity->fits($subscription->school, $this->capacity->permittedOn($subscription, $plan));
            $change = (new SubscriptionChange)->forceFill([
                'school_id' => $subscription->school_id,
                'school_subscription_id' => $subscription->getKey(),
                'type' => SubscriptionChangeType::Downgrade,
                'status' => SubscriptionChangeStatus::Scheduled,
                'from_plan_id' => $current->getKey(),
                'to_plan_id' => $plan->getKey(),
                'billing_frequency' => $subscription->billing_frequency,
                'effective_at' => $subscription->current_period_end,
                'currency' => $subscription->currency,
                'blocked_reason' => $fits ? null : 'Active students currently exceed the target plan capacity. Reduce active enrolments or buy additional capacity before the renewal.',
                'requested_by' => $actor->getKey(),
            ]);
            $change->save();

            $this->history->record($subscription, SubscriptionEventType::DowngradeScheduled, [
                'change' => $change->public_id, 'to' => $plan->code, 'effective_at' => $change->effective_at->toIso8601String(), 'capacity_ok' => $fits,
            ], $actor);
            $this->engine->refreshRenewal($subscription, 'Downgrade scheduled');
            $this->notifier->send($subscription, 'downgrade_scheduled', 'Downgrade scheduled', "The subscription moves to the {$plan->name} plan at the next renewal ({$change->effective_at->toFormattedDayDateString()}).");

            return $change;
        });

        $this->record($actor, 'subscription.downgrade_scheduled', $change, ['to' => $plan->code, 'effective_at' => $change->effective_at->toIso8601String()], $school);

        return $change;
    }

    /** Cancels a scheduled downgrade or an unpaid upgrade. */
    public function cancelChange(User $actor, School $school, SubscriptionChange $change): void
    {
        $this->authorize($actor, 'manage', $school);

        $this->locks->run($school, function (?SchoolSubscription $subscription) use ($actor, $change) {
            $subscription = $this->requireSubscription($subscription);
            $change = SubscriptionChange::query()->forSchool($subscription->school_id)->whereKey($change->getKey())->lockForUpdate()->firstOrFail();

            if (! $change->status->isOpen()) {
                throw ValidationException::withMessages(['change' => 'This change is no longer open.']);
            }

            $change->forceFill(['status' => SubscriptionChangeStatus::Cancelled, 'cancelled_at' => now()])->save();

            if ($change->billing_action_id) {
                $action = SubscriptionBillingAction::query()->forSchool($subscription->school_id)->find($change->billing_action_id);
                $action && $this->billing->cancel($action, 'Change cancelled');
            }

            $this->history->record($subscription, $change->type === SubscriptionChangeType::Downgrade ? SubscriptionEventType::DowngradeCancelled : SubscriptionEventType::ChangeCancelled,
                ['change' => $change->public_id], $actor);

            if ($change->type === SubscriptionChangeType::Downgrade) {
                $this->engine->refreshRenewal($subscription, 'Downgrade cancelled');
            }
        });

        $this->record($actor, 'subscription.change_cancelled', $change, ['type' => $change->type->value], $school);
    }

    // ---------------------------------------------------------------- cancellation

    /**
     * A paid subscription stays available until the end of its paid period; trials and unpaid requests end at once.
     * No school data is deleted.
     */
    public function cancel(User $actor, School $school, string $reason): SchoolSubscription
    {
        $this->authorize($actor, 'manage', $school);
        $reason = trim($reason);

        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['reason' => 'Give a reason for the cancellation (at least 5 characters).']);
        }

        $subscription = $this->locks->run($school, function (?SchoolSubscription $subscription) use ($actor, $reason) {
            $subscription = $this->requireSubscription($subscription);
            $subscription->forceFill(['cancellation_requested_at' => now(), 'cancellation_reason' => $reason]);

            $paidTimeLeft = $subscription->current_period_end !== null && $subscription->current_period_end->isAfter(now());

            if (in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::PastDue], true) && $paidTimeLeft) {
                if ($subscription->cancel_at_period_end) {
                    throw ValidationException::withMessages(['reason' => 'Cancellation is already scheduled.']);
                }

                $subscription->forceFill(['cancel_at_period_end' => true])->save();
                $this->billing->cancelPending($subscription, [BillingActionType::Renewal, BillingActionType::Upgrade], 'Cancellation requested');
                $this->engine->cancelOpenChanges($subscription, 'Cancellation requested');
                $this->history->record($subscription, SubscriptionEventType::CancellationRequested, ['reason' => $reason, 'ends_at' => $subscription->current_period_end->toIso8601String()], $actor);

                return $subscription;
            }

            if (! in_array($subscription->status, [SubscriptionStatus::Trial, SubscriptionStatus::PendingPayment, SubscriptionStatus::Active, SubscriptionStatus::PastDue, SubscriptionStatus::GracePeriod], true)) {
                throw ValidationException::withMessages(['reason' => "A {$subscription->status->label()} subscription cannot be cancelled."]);
            }

            $subscription->save();
            $this->billing->cancelPending($subscription, [BillingActionType::NewSubscription, BillingActionType::Reactivation], 'Subscription cancelled');
            $this->engine->end($subscription, SubscriptionStatus::Cancelled, 'Cancelled by request', $actor);

            return $subscription;
        });

        $this->record($actor, 'subscription.cancelled', $subscription, ['reason' => $reason, 'at_period_end' => $subscription->cancel_at_period_end, 'status' => $subscription->status->value], $school);

        return $subscription;
    }

    // ---------------------------------------------------------------- platform-only actions

    public function suspend(User $actor, School $school, string $reason): SchoolSubscription
    {
        $this->authorize($actor, 'administer', $school);
        $reason = trim($reason);

        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['reason' => 'A reason is required to suspend a subscription.']);
        }

        $subscription = $this->locks->run($school, function (?SchoolSubscription $subscription) use ($actor, $reason) {
            $subscription = $this->requireSubscription($subscription);
            $previous = $subscription->status;
            $this->engine->transition($subscription, SubscriptionStatus::Suspended);
            $subscription->forceFill(['status_before_suspension' => $previous, 'suspended_at' => now(), 'suspension_reason' => $reason])->save();
            $this->history->record($subscription, SubscriptionEventType::Suspended, ['reason' => $reason], $actor, $previous, SubscriptionStatus::Suspended);
            $this->notifier->send($subscription, 'suspended', 'Subscription suspended', 'The subscription was suspended by the platform. School data is kept.');

            return $subscription;
        });

        $this->record($actor, 'subscription.suspended', $subscription, ['reason' => $reason], $school);

        return $subscription;
    }

    /** Lifts a suspension and restores the previous state; time limits that passed meanwhile apply straight away. */
    public function unsuspend(User $actor, School $school): SchoolSubscription
    {
        $this->authorize($actor, 'administer', $school);

        $subscription = $this->locks->run($school, function (?SchoolSubscription $subscription) use ($actor) {
            $subscription = $this->requireSubscription($subscription);

            if ($subscription->status !== SubscriptionStatus::Suspended) {
                throw ValidationException::withMessages(['status' => 'The subscription is not suspended.']);
            }

            $restore = $subscription->status_before_suspension ?? SubscriptionStatus::Expired;
            $this->engine->transition($subscription, $restore);
            $subscription->forceFill(['status_before_suspension' => null, 'suspended_at' => null, 'suspension_reason' => null])->save();
            $this->history->record($subscription, SubscriptionEventType::Unsuspended, [], $actor, SubscriptionStatus::Suspended, $restore);

            $this->engine->expireTrial($subscription) || $this->engine->rollover($subscription);
            $this->engine->expireGrace($subscription);

            return $subscription;
        });

        $this->record($actor, 'subscription.unsuspended', $subscription, ['status' => $subscription->status->value], $school);

        return $subscription;
    }

    /**
     * Negotiated Enterprise terms (capacity, SMS, storage, price). Capacity cannot be cut below the active students.
     *
     * @param  array<string, mixed>  $terms
     */
    public function updateTerms(User $actor, School $school, array $terms): SchoolSubscription
    {
        $this->authorize($actor, 'administer', $school);

        $plan = $this->requireSubscription(SchoolSubscription::query()->forSchool($school)->first())->plan()->firstOrFail();
        $terms = $this->validateTerms($actor, $plan, $terms, requireCapacity: false);

        $subscription = $this->locks->run($school, function (?SchoolSubscription $subscription) use ($terms, $school, $plan, $actor) {
            $subscription = $this->requireSubscription($subscription);

            if ($terms === [] || $subscription->subscription_plan_id !== $plan->getKey()) {
                throw ValidationException::withMessages(['terms' => 'Custom terms apply to custom (Enterprise) plans only.']);
            }

            if (array_key_exists('student_capacity', $terms) && ! $this->capacity->fits($school, $this->capacity->permittedOn($subscription, $plan, $terms['student_capacity']))) {
                throw ValidationException::withMessages(['student_capacity' => 'The new capacity is below the school\'s active students.']);
            }

            $before = $subscription->only(['student_capacity_override', 'sms_allowance_override', 'storage_quota_override_mb', 'price_override']);
            $map = ['student_capacity' => 'student_capacity_override', 'sms_allowance' => 'sms_allowance_override', 'storage_quota_mb' => 'storage_quota_override_mb', 'price' => 'price_override'];

            foreach ($terms as $key => $value) {
                $subscription->{$map[$key]} = $value;
            }

            $subscription->save();
            $this->history->record($subscription, SubscriptionEventType::EntitlementsConfigured, ['before' => $before, 'after' => $terms], $actor);

            if (array_key_exists('student_capacity', $terms)) {
                $this->history->record($subscription, SubscriptionEventType::CapacityChanged, ['custom_capacity' => $terms['student_capacity']], $actor);
            }

            $this->engine->refreshRenewal($subscription, 'Terms changed');

            return $subscription;
        });

        $this->record($actor, 'subscription.terms_updated', $subscription, ['fields' => array_keys($terms)], $school);

        return $subscription;
    }

    // ---------------------------------------------------------------- helpers

    private function authorize(User $actor, string $ability, School $school): void
    {
        Gate::forUser($actor)->authorize($ability, [SchoolSubscription::class, $school]);
    }

    private function requireSubscription(?SchoolSubscription $subscription): SchoolSubscription
    {
        return $subscription ?? throw ValidationException::withMessages(['subscription' => 'This school has no subscription yet.']);
    }

    private function assertNoOpenChange(SchoolSubscription $subscription): void
    {
        if (SubscriptionChange::query()->forSchool($subscription->school_id)->where('school_subscription_id', $subscription->getKey())->open()->exists()) {
            throw ValidationException::withMessages(['plan' => 'Another plan change is already open. Cancel it first.']);
        }
    }

    /** Inactive plans cannot be chosen; custom (Enterprise) plans are arranged by the platform only. */
    private function assertSelectable(User $actor, SubscriptionPlan $plan): void
    {
        if (! $plan->is_active) {
            throw ValidationException::withMessages(['plan' => 'This plan is not available.']);
        }

        if ($plan->has_custom_capacity && $this->context->hasSchool()) {
            throw ValidationException::withMessages(['plan' => 'The '.$plan->name.' plan is arranged with the platform team. Contact us.']);
        }
    }

    /**
     * Enterprise terms: only for custom plans, only from the platform; a negotiated price also needs billing permission.
     *
     * @param  array<string, mixed>  $terms
     * @return array<string, mixed>
     */
    private function validateTerms(User $actor, SubscriptionPlan $plan, array $terms, bool $requireCapacity): array
    {
        $terms = array_intersect_key(array_filter($terms, fn ($v) => $v !== null && $v !== ''), array_flip(['student_capacity', 'sms_allowance', 'storage_quota_mb', 'price']));

        if (! $plan->has_custom_capacity) {
            return [];
        }

        if ($this->context->hasSchool()) {
            throw ValidationException::withMessages(['plan' => 'Custom terms are set by the platform team.']);
        }

        if (array_key_exists('price', $terms)) {
            Gate::forUser($actor)->authorize('setCommercialTerms', SchoolSubscription::class);

            if (! preg_match('/^\d{1,10}(\.\d{1,2})?$/', (string) $terms['price']) || ! Money::of((string) $terms['price'], 'GHS')->isPositive()) {
                throw ValidationException::withMessages(['price' => 'Enter a positive amount with at most two decimals.']);
            }

            $terms['price'] = Money::of((string) $terms['price'], (string) config('subscriptions.currency'))->amount();
        }

        foreach (['student_capacity', 'sms_allowance', 'storage_quota_mb'] as $key) {
            if (array_key_exists($key, $terms)) {
                if (filter_var($terms[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => $key === 'student_capacity' ? 1 : 0]]) === false) {
                    throw ValidationException::withMessages([$key => 'Enter a whole number.']);
                }
                $terms[$key] = (int) $terms[$key];
            }
        }

        if ($requireCapacity && ! array_key_exists('student_capacity', $terms)) {
            throw ValidationException::withMessages(['student_capacity' => 'Set the custom student capacity for this plan.']);
        }

        return $terms;
    }

    private function reference(): string
    {
        do {
            $reference = 'SUB-'.strtoupper(Str::random(10));
        } while (SchoolSubscription::query()->withoutGlobalScopes()->where('reference', $reference)->exists());

        return $reference;
    }

    /**
     * Audit in the log of the context the request came from: the school's own log for school managers, the platform log
     * (with the school) for platform administrators.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function record(User $actor, string $action, Model $target, array $metadata, School $school): void
    {
        $this->audit->record($this->context->hasSchool() ? $action : 'platform.'.$action, $target, $metadata, $school, $actor);
    }
}

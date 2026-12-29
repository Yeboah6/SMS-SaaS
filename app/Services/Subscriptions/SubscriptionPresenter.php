<?php

namespace App\Services\Subscriptions;

use App\Enums\Subscriptions\AddonType;
use App\Enums\Subscriptions\BillingFrequency;
use App\Enums\Subscriptions\Feature;
use App\Models\Platform\School;
use App\Models\Subscriptions\Addon;
use App\Models\Subscriptions\Price;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionAddon;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Models\Subscriptions\SubscriptionChange;
use App\Models\Subscriptions\SubscriptionEvent;
use App\Models\Subscriptions\SubscriptionPeriod;
use App\Models\Subscriptions\SubscriptionPlan;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * Builds the page data for subscription screens (platform and school). Read-only; callers must already be authorized
 * for the school. Amounts are sent as two-decimal strings with their currency, never as floats.
 */
class SubscriptionPresenter
{
    public function __construct(
        private readonly EntitlementService $entitlements,
        private readonly CapacityService $capacity,
        private readonly SmsWalletService $sms,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(SchoolSubscription $subscription): array
    {
        $subscription->loadMissing('plan', 'school');

        return [
            'publicId' => $subscription->public_id,
            'reference' => $subscription->reference,
            'school' => ['name' => $subscription->school->name, 'publicId' => $subscription->school->public_id],
            'plan' => ['code' => $subscription->plan->code, 'name' => $subscription->plan->name, 'publicId' => $subscription->plan->public_id, 'custom' => $subscription->plan->has_custom_capacity],
            'status' => $subscription->status->value,
            'billingFrequency' => $subscription->billing_frequency?->value,
            'price' => $subscription->price_amount !== null ? ['amount' => (string) $subscription->price_amount, 'currency' => $subscription->currency] : null,
            'priceOverride' => $subscription->price_override !== null ? (string) $subscription->price_override : null,
            'trialStartedAt' => $subscription->trial_started_at?->toIso8601String(),
            'trialEndsAt' => $subscription->trial_ends_at?->toIso8601String(),
            'currentPeriodStart' => $subscription->current_period_start?->toIso8601String(),
            'currentPeriodEnd' => $subscription->current_period_end?->toIso8601String(),
            'nextRenewalAt' => $subscription->status->grantsAccess() && ! $subscription->cancel_at_period_end ? $subscription->current_period_end?->toIso8601String() : null,
            'graceEndsAt' => $subscription->grace_ends_at?->toIso8601String(),
            'pastDueAt' => $subscription->past_due_at?->toIso8601String(),
            'cancelAtPeriodEnd' => $subscription->cancel_at_period_end,
            'cancellationRequestedAt' => $subscription->cancellation_requested_at?->toIso8601String(),
            'cancellationReason' => $subscription->cancellation_reason,
            'cancelledAt' => $subscription->cancelled_at?->toIso8601String(),
            'expiredAt' => $subscription->expired_at?->toIso8601String(),
            'suspendedAt' => $subscription->suspended_at?->toIso8601String(),
            'suspensionReason' => $subscription->suspension_reason,
            'activatedAt' => $subscription->activated_at?->toIso8601String(),
            'terms' => [
                'studentCapacity' => $subscription->student_capacity_override,
                'smsAllowance' => $subscription->sms_allowance_override,
                'storageQuotaMb' => $subscription->storage_quota_override_mb,
            ],
            'createdAt' => $subscription->created_at->toIso8601String(),
        ];
    }

    /**
     * Everything shown on a subscription page: the overview and the usage and history below it.
     *
     * @return array<string, mixed>
     */
    public function details(SchoolSubscription $subscription, int $eventLimit = 50): array
    {
        return array_map(fn (Closure $part): mixed => $part(), [...$this->overview($subscription), ...$this->secondary($subscription, $eventLimit)]);
    }

    /**
     * The first screen of a subscription page and what decides which plan actions are offered: the subscription, its
     * entitlements, plan changes and payment requests. Each part is a callable, so it is only built when it is sent.
     *
     * @return array<string, Closure(): mixed>
     */
    public function overview(SchoolSubscription $subscription): array
    {
        $subscription->loadMissing('plan.features', 'school');
        $scope = $this->scope($subscription);

        return [
            'subscription' => fn (): array => $this->summary($subscription),
            'entitlements' => fn (): array => $this->entitlements->fromSubscription($subscription)->toArray(),
            'changes' => fn (): array => $scope(SubscriptionChange::query())->with(['fromPlan:id,name', 'toPlan:id,name'])->latest('id')->limit(20)->get()->map(fn (SubscriptionChange $c): array => [
                'publicId' => $c->public_id, 'type' => $c->type->value, 'status' => $c->status->value, 'from' => $c->fromPlan->name, 'to' => $c->toPlan->name,
                'effectiveAt' => $c->effective_at?->toIso8601String(), 'amount' => $c->prorated_amount !== null ? (string) $c->prorated_amount : null,
                'currency' => $c->currency, 'blockedReason' => $c->blocked_reason, 'open' => $c->status->isOpen(), 'createdAt' => $c->created_at->toIso8601String(),
            ])->all(),
            'billingActions' => fn (): array => $scope(SubscriptionBillingAction::query())->latest('id')->limit(30)->get()->map(fn (SubscriptionBillingAction $a): array => [
                'publicId' => $a->public_id, 'reference' => $a->reference, 'type' => $a->type->value, 'status' => $a->status->value,
                'amount' => (string) $a->amount, 'currency' => $a->currency, 'description' => $a->description,
                'dueAt' => $a->due_at?->toIso8601String(), 'expiresAt' => $a->expires_at?->toIso8601String(), 'paidAt' => $a->paid_at?->toIso8601String(),
                'failures' => $a->failure_count, 'lastFailureReason' => $a->last_failure_reason, 'cancellationReason' => $a->cancellation_reason,
                'createdAt' => $a->created_at->toIso8601String(),
            ])->all(),
        ];
    }

    /**
     * Usage and history, below the first screen: student capacity, SMS credits, periods, add-ons and events. Callables,
     * so a page can send them after it appears (Inertia deferred props).
     *
     * @return array<string, Closure(): mixed>
     */
    public function secondary(SchoolSubscription $subscription, int $eventLimit = 50): array
    {
        $school = $subscription->loadMissing('plan.features', 'school')->school;
        $scope = $this->scope($subscription);

        return [
            'capacity' => fn (): array => $this->capacity->summary($school),
            'sms' => fn (): array => $this->sms->breakdown($school),
            'periods' => fn (): array => $scope(SubscriptionPeriod::query())->with('plan:id,name')->latest('starts_at')->limit(24)->get()->map(fn (SubscriptionPeriod $p): array => [
                'kind' => $p->kind, 'plan' => $p->plan_snapshot['name'] ?? $p->plan->name, 'billingFrequency' => $p->billing_frequency?->value,
                'startsAt' => $p->starts_at->toIso8601String(), 'endsAt' => $p->ends_at->toIso8601String(),
                'amount' => $p->amount !== null ? (string) $p->amount : null, 'currency' => $p->currency,
            ])->all(),
            'addons' => fn (): array => $scope(SubscriptionAddon::query())->latest('id')->limit(50)->get()->map(fn (SubscriptionAddon $a): array => [
                'publicId' => $a->public_id, 'name' => $a->addon_snapshot['name'] ?? '', 'type' => $a->type->value, 'quantity' => $a->quantity, 'units' => $a->units,
                'amount' => (string) $a->amount, 'currency' => $a->currency, 'status' => $a->status->value, 'fulfilmentStatus' => $a->fulfilment_status->value,
                'fulfilmentNotes' => $a->fulfilment_notes, 'recurring' => $a->type->isRecurring(), 'service' => $a->type->isService(),
                'activatedAt' => $a->activated_at?->toIso8601String(), 'createdAt' => $a->created_at->toIso8601String(),
            ])->all(),
            'events' => fn (): array => $scope(SubscriptionEvent::query())->with('actor:id,name')->latest('id')->limit($eventLimit)->get()->map(fn (SubscriptionEvent $e) => $this->event($e))->all(),
        ];
    }

    /**
     * Limits a query to the subscription's own school and records.
     *
     * @return Closure(Builder): Builder
     */
    private function scope(SchoolSubscription $subscription): Closure
    {
        $school = $subscription->school;

        return fn (Builder $query): Builder => $query->forSchool($school)->where('school_subscription_id', $subscription->getKey());
    }

    /**
     * @return array<string, mixed>
     */
    public function event(SubscriptionEvent $event): array
    {
        return [
            'id' => $event->id,
            'type' => $event->type->value,
            'label' => $event->type->label(),
            'fromStatus' => $event->from_status,
            'toStatus' => $event->to_status,
            'actor' => $event->actor?->name,
            'school' => $event->relationLoaded('school') && $event->school ? ['name' => $event->school->name, 'publicId' => $event->school->public_id] : null,
            'subscription' => $event->relationLoaded('subscription') && $event->subscription ? $event->subscription->public_id : null,
            'data' => collect($event->data ?? [])->filter(fn ($v) => is_scalar($v) || $v === null)->map(fn ($v) => is_bool($v) ? ($v ? 'yes' : 'no') : (string) $v)->all(),
            'at' => $event->occurred_at->toIso8601String(),
        ];
    }

    /**
     * Plans a school may choose, with their configured prices (null = not yet set).
     *
     * @return array<int, array<string, mixed>>
     */
    public function selectablePlans(bool $includeCustom): array
    {
        return SubscriptionPlan::query()->active()->ordered()->with(['features', 'currentPrices'])->get()
            ->filter(fn (SubscriptionPlan $p) => $includeCustom || ! $p->has_custom_capacity)
            ->map(fn (SubscriptionPlan $plan): array => $this->plan($plan))->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function plan(SubscriptionPlan $plan): array
    {
        $plan->loadMissing(['features', 'currentPrices']);
        $prices = [];

        foreach (BillingFrequency::cases() as $frequency) {
            $price = $plan->currentPrices->first(fn (Price $p) => $p->billing_frequency === $frequency->value && $p->currency === config('subscriptions.currency'));
            $prices[$frequency->value] = $price ? ['amount' => (string) $price->amount, 'currency' => $price->currency, 'derived' => $price->is_derived] : null;
        }

        return [
            'publicId' => $plan->public_id,
            'code' => $plan->code,
            'name' => $plan->name,
            'description' => $plan->description,
            'sortOrder' => $plan->sort_order,
            'baseStudentCapacity' => $plan->base_student_capacity,
            'customCapacity' => $plan->has_custom_capacity,
            'smsAllowancePerTerm' => $plan->sms_allowance_per_term,
            'storageQuotaMb' => $plan->storage_quota_mb,
            'active' => $plan->is_active,
            'features' => $plan->features->pluck('feature_key')->sort()->values()->map(fn (string $k) => ['key' => $k, 'label' => Feature::tryFrom($k)?->label() ?? $k])->all(),
            'prices' => $prices,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function addon(Addon $addon): array
    {
        $addon->loadMissing('currentPrices');

        return [
            'publicId' => $addon->public_id,
            'code' => $addon->code,
            'name' => $addon->name,
            'description' => $addon->description,
            'type' => $addon->type->value,
            'typeLabel' => $addon->type->label(),
            'recurring' => $addon->type->isRecurring(),
            'unitQuantity' => $addon->unit_quantity,
            'unitLabel' => $addon->type->unitLabel(),
            'maxPerPurchase' => $addon->max_per_purchase,
            'sortOrder' => $addon->sort_order,
            'active' => $addon->is_active,
            'prices' => $addon->currentPrices->where('currency', config('subscriptions.currency'))
                ->mapWithKeys(fn (Price $p) => [$p->billing_frequency => (string) $p->amount])->all(),
        ];
    }

    /**
     * Add-ons the school could buy on its current plan.
     *
     * @return array<int, array<string, mixed>>
     */
    public function purchasableAddons(SchoolSubscription $subscription): array
    {
        return Addon::query()->active()->whereHas('plans', fn ($q) => $q->whereKey($subscription->subscription_plan_id))
            // Phase 13.1: storage add-ons are offered only once the plan's storage allowance is configured.
            ->when($subscription->baseStorageMb() === null, fn ($q) => $q->where('type', '!=', AddonType::Storage->value))
            ->orderBy('sort_order')->get()->map(fn (Addon $a) => $this->addon($a))->all();
    }

    /**
     * Data for a school without a subscription yet.
     *
     * @return array<string, mixed>
     */
    public function none(School $school): array
    {
        return ['subscription' => null, 'entitlements' => SchoolEntitlements::none()->toArray(), 'capacity' => $this->capacity->summary($school), 'sms' => $this->sms->breakdown($school),
            'periods' => [], 'changes' => [], 'billingActions' => [], 'addons' => [], 'events' => []];
    }
}

<?php

namespace App\Services\Subscriptions;

use App\Enums\Subscriptions\AddonType;
use App\Enums\Subscriptions\BillingActionStatus;
use App\Enums\Subscriptions\BillingActionType;
use App\Enums\Subscriptions\BillingFrequency;
use App\Models\Subscriptions\Price;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionAddon;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Creates and withdraws billing actions: the amounts the payment layer must collect. Amounts are always computed here
 * from configured prices; no caller (and no browser) can supply one.
 */
class BillingActionService
{
    public function __construct(private readonly PriceResolver $prices) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function create(
        SchoolSubscription $subscription,
        BillingActionType $type,
        Money $amount,
        string $description,
        array $payload,
        ?User $actor = null,
        ?CarbonInterface $dueAt = null,
        ?CarbonInterface $expiresAt = null,
        ?string $idempotencyKey = null,
    ): SubscriptionBillingAction {
        $action = (new SubscriptionBillingAction)->forceFill([
            'reference' => $this->reference(),
            'school_id' => $subscription->school_id,
            'school_subscription_id' => $subscription->getKey(),
            'type' => $type,
            'status' => BillingActionStatus::Pending,
            'currency' => $amount->currency,
            'amount' => $amount->amount(),
            'description' => $description,
            'payload' => $payload,
            'due_at' => $dueAt ?? now(),
            'expires_at' => $expiresAt,
            'idempotency_key' => $idempotencyKey,
            'created_by' => $actor?->getKey(),
        ]);
        $action->save();

        return $action;
    }

    public function cancel(SubscriptionBillingAction $action, string $reason): void
    {
        if ($action->status !== BillingActionStatus::Pending) {
            return;
        }

        $action->forceFill(['status' => BillingActionStatus::Cancelled, 'cancelled_at' => now(), 'cancellation_reason' => $reason])->save();
    }

    /**
     * @param  array<int, BillingActionType>  $types
     */
    public function cancelPending(SchoolSubscription $subscription, array $types, string $reason): int
    {
        $actions = SubscriptionBillingAction::query()->forSchool($subscription->school_id)
            ->where('school_subscription_id', $subscription->getKey())
            ->where('status', BillingActionStatus::Pending->value)
            ->whereIn('type', array_map(fn (BillingActionType $t) => $t->value, $types))
            ->lockForUpdate()->get();

        $actions->each(fn (SubscriptionBillingAction $a) => $this->cancel($a, $reason));

        return $actions->count();
    }

    public function pending(SchoolSubscription $subscription, BillingActionType $type): ?SubscriptionBillingAction
    {
        return SubscriptionBillingAction::query()->forSchool($subscription->school_id)
            ->where('school_subscription_id', $subscription->getKey())
            ->where('type', $type->value)->where('status', BillingActionStatus::Pending->value)
            ->latest('id')->first();
    }

    /**
     * Amount of one full period on $plan, plus every active recurring add-on.
     *
     * @return array{amount: Money, plan: array{money: Money, price: Price|null}, addons: array<int, array<string, mixed>>}
     */
    public function renewalAmount(SchoolSubscription $subscription, SubscriptionPlan $plan, BillingFrequency $frequency): array
    {
        $planPrice = $this->prices->requireForSubscription($subscription, $plan, $frequency);
        $total = $planPrice['money'];
        $lines = [];

        $addons = SubscriptionAddon::query()->forSchool($subscription->school_id)->where('school_subscription_id', $subscription->getKey())
            ->active()->whereIn('type', [AddonType::StudentCapacity->value, AddonType::Storage->value])->with('addon')->get();

        foreach ($addons as $addon) {
            $unit = $this->prices->addon($addon->addon, $frequency) ?? Money::of((string) $addon->unit_price, $addon->currency);
            $line = $unit->times($addon->quantity)->round();
            $total = $total->plus($line);
            $lines[] = ['subscription_addon_id' => $addon->getKey(), 'addon' => $addon->addon->code, 'quantity' => $addon->quantity, 'unit_price' => $unit->amount(), 'amount' => $line->amount()];
        }

        return ['amount' => $total, 'plan' => $planPrice, 'addons' => $lines];
    }

    private function reference(): string
    {
        do {
            $reference = 'BA-'.now()->format('ym').'-'.strtoupper(Str::random(8));
        } while (SubscriptionBillingAction::query()->withoutGlobalScopes()->where('reference', $reference)->exists());

        return $reference;
    }
}

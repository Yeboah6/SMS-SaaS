<?php

namespace App\Services\Subscriptions;

use App\Enums\Payments\InvoiceStatus;
use App\Enums\Subscriptions\AddonType;
use App\Enums\Subscriptions\BillingActionStatus;
use App\Enums\Subscriptions\BillingActionType;
use App\Enums\Subscriptions\FulfilmentStatus;
use App\Enums\Subscriptions\SubscriptionAddonStatus;
use App\Enums\Subscriptions\SubscriptionEventType;
use App\Enums\Subscriptions\SubscriptionStatus;
use App\Models\Payments\Invoice;
use App\Models\Platform\School;
use App\Models\Subscriptions\Addon;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionAddon;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Add-on purchases. A request only quotes the amount (from configured prices) and creates a billing action; the add-on
 * starts to count (capacity, storage, SMS credits, service delivery) only after a verified payment confirmation.
 */
class AddonPurchaseService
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
        private readonly AuditLogger $audit,
    ) {}

    /** Recurring add-ons are prorated for the rest of the current period, then billed with each renewal. */
    public function request(User $actor, School $school, Addon $addon, int $quantity): SubscriptionAddon
    {
        Gate::forUser($actor)->authorize('manage', [SchoolSubscription::class, $school]);

        if ($quantity < 1 || $quantity > 1000) {
            throw ValidationException::withMessages(['quantity' => 'Choose a quantity between 1 and 1000.']);
        }

        $purchase = $this->locks->run($school, function (?SchoolSubscription $subscription) use ($actor, $addon, $quantity) {
            if ($subscription === null || $subscription->status !== SubscriptionStatus::Active || $subscription->cancel_at_period_end) {
                throw ValidationException::withMessages(['addon' => 'Add-ons can be bought on an active, paid subscription.']);
            }

            $addon = Addon::query()->whereKey($addon->getKey())->firstOrFail();

            if (! $addon->is_active || ! $addon->plans()->whereKey($subscription->subscription_plan_id)->exists()) {
                throw ValidationException::withMessages(['addon' => 'This add-on is not available on the current plan.']);
            }

            if ($addon->type->hasUnits() && ! $addon->unit_quantity) {
                throw ValidationException::withMessages(['addon' => 'This add-on is not fully configured yet.']);
            }

            // Phase 13.1: storage add-ons add to the plan's storage allowance. While that is not configured uploads are
            // refused anyway, so the school would pay for storage it cannot use.
            if ($addon->type === AddonType::Storage && $subscription->baseStorageMb() === null) {
                throw ValidationException::withMessages(['addon' => 'Storage can be added once the storage allowance of the plan has been configured.']);
            }

            if ($addon->max_per_purchase !== null && $quantity > $addon->max_per_purchase) {
                throw ValidationException::withMessages(['quantity' => "At most {$addon->max_per_purchase} of this add-on can be bought at a time."]);
            }

            // One open request per add-on: a second click, a second tab or a retried form must not create a second
            // invoice for the same thing. The school pays or withdraws the open request first. The subscription row
            // is locked (SubscriptionLocks), so two concurrent requests cannot both pass this check.
            if ($this->openRequest($subscription, $addon) !== null) {
                throw ValidationException::withMessages(['addon' => 'An earlier request for this add-on is still awaiting payment. Pay or withdraw it first.']);
            }

            $unitPrice = $this->prices->requireAddon($addon, $subscription->billing_frequency);
            $fraction = $addon->type->isRecurring()
                ? $this->calculator->remainingFraction($subscription->current_period_start, $subscription->current_period_end, now())
                : null;
            $amount = $this->calculator->quantity($unitPrice, $quantity, $fraction);

            if (! $amount->isPositive()) {
                throw ValidationException::withMessages(['addon' => 'Nothing is left of the current period to add this to. Buy it after the renewal.']);
            }

            $purchase = (new SubscriptionAddon)->forceFill([
                'school_id' => $subscription->school_id,
                'school_subscription_id' => $subscription->getKey(),
                'addon_id' => $addon->getKey(),
                'type' => $addon->type,
                'quantity' => $quantity,
                'units' => $addon->type->hasUnits() ? $quantity * $addon->unit_quantity : null,
                'currency' => $unitPrice->currency,
                'unit_price' => $unitPrice->amount(),
                'amount' => $amount->amount(),
                'billing_frequency' => $addon->type->isRecurring() ? $subscription->billing_frequency : null,
                'addon_snapshot' => $addon->snapshot(),
                'status' => SubscriptionAddonStatus::PendingPayment,
                'fulfilment_status' => FulfilmentStatus::NotApplicable,
                'requested_by' => $actor->getKey(),
            ]);
            $purchase->save();

            $action = $this->billing->create($subscription, BillingActionType::AddonPurchase, $amount,
                "{$addon->name} x {$quantity}".($fraction ? ' (rest of current period)' : ''), [
                    'subscription_addon_ids' => [$purchase->getKey()],
                    'addon_id' => $addon->getKey(),
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice->amount(),
                    'remaining_fraction' => $fraction ? (string) $fraction : null,
                ], $actor);
            $purchase->forceFill(['billing_action_id' => $action->getKey()])->save();

            $this->history->record($subscription, SubscriptionEventType::AddonRequested, [
                'addon' => $addon->code, 'quantity' => $quantity, 'amount' => $purchase->amount, 'billing_action' => $action->reference,
            ], $actor);

            return $purchase;
        });

        $this->audit->record(($this->context->hasSchool() ? '' : 'platform.').'subscription.addon_requested', $purchase, [
            'addon' => $addon->code, 'quantity' => $quantity, 'amount' => $purchase->amount,
        ], $school, $actor);

        return $purchase;
    }

    /**
     * Withdraws an unpaid add-on request: its billing action and invoice are cancelled (BillingActionObserver). A
     * request with a payment in progress at the provider cannot be withdrawn here; the payment is verified first.
     */
    public function withdraw(User $actor, School $school, SubscriptionAddon $purchase): void
    {
        Gate::forUser($actor)->authorize('manage', [SchoolSubscription::class, $school]);

        $this->locks->run($school, function (?SchoolSubscription $subscription) use ($actor, $school, $purchase) {
            $purchase = SubscriptionAddon::query()->forSchool($school)->whereKey($purchase->getKey())->lockForUpdate()->firstOrFail();
            $action = $purchase->billing_action_id
                ? SubscriptionBillingAction::query()->forSchool($school)->whereKey($purchase->billing_action_id)->lockForUpdate()->first()
                : null;

            if ($subscription === null || $purchase->status !== SubscriptionAddonStatus::PendingPayment || $action?->status !== BillingActionStatus::Pending) {
                throw ValidationException::withMessages(['addon' => 'Only an add-on request that is still awaiting payment can be withdrawn.']);
            }

            $invoice = Invoice::query()->forSchool($school)->where('subscription_billing_action_id', $action->getKey())->first();

            if ($invoice?->status === InvoiceStatus::Pending) {
                throw ValidationException::withMessages(['addon' => 'A payment for this request is in progress. Check the payment status before withdrawing it.']);
            }

            $this->billing->cancel($action, 'Withdrawn by the school');
            $purchase->forceFill(['status' => SubscriptionAddonStatus::Cancelled, 'cancelled_at' => now()])->save();
            $this->history->record($subscription, SubscriptionEventType::AddonWithdrawn, ['subscription_addon' => $purchase->public_id, 'billing_action' => $action->reference], $actor);
        });

        $this->audit->record(($this->context->hasSchool() ? '' : 'platform.').'subscription.addon_withdrawn', $purchase, [
            'addon' => $purchase->addon_snapshot['code'] ?? null, 'quantity' => $purchase->quantity,
        ], $school, $actor);
    }

    /** The add-on request of this subscription that is still waiting to be paid, if any. */
    public function openRequest(SchoolSubscription $subscription, Addon $addon): ?SubscriptionAddon
    {
        return SubscriptionAddon::query()->forSchool($subscription->school_id)
            ->where('addon_id', $addon->getKey())
            ->where('status', SubscriptionAddonStatus::PendingPayment->value)
            ->whereHas('billingAction', fn ($q) => $q->where('status', BillingActionStatus::Pending->value))
            ->first();
    }

    /**
     * Removes a recurring add-on (platform only). Capacity can never be removed while the active students need it.
     */
    public function remove(User $actor, School $school, SubscriptionAddon $purchase, string $reason): void
    {
        Gate::forUser($actor)->authorize('administer', [SchoolSubscription::class, $school]);

        $this->locks->run($school, function (?SchoolSubscription $subscription) use ($actor, $school, $purchase, $reason) {
            $purchase = SubscriptionAddon::query()->forSchool($school)->whereKey($purchase->getKey())->lockForUpdate()->firstOrFail();

            if ($subscription === null || $purchase->school_subscription_id !== $subscription->getKey() || $purchase->status !== SubscriptionAddonStatus::Active || ! $purchase->type->isRecurring()) {
                throw ValidationException::withMessages(['addon' => 'Only an active recurring add-on can be removed.']);
            }

            if ($purchase->type === AddonType::StudentCapacity) {
                $permitted = $this->capacity->permittedOn($subscription, $subscription->plan()->firstOrFail(), removedPlaces: (int) $purchase->units);

                if (! $this->capacity->fits($school, $permitted)) {
                    throw ValidationException::withMessages(['addon' => 'Removing this capacity would put the school above its permitted active students.']);
                }
            }

            $purchase->forceFill(['status' => SubscriptionAddonStatus::Cancelled, 'cancelled_at' => now()])->save();
            $this->history->record($subscription, SubscriptionEventType::AddonRemoved, ['subscription_addon' => $purchase->public_id, 'reason' => $reason, 'units' => $purchase->units], $actor);

            if ($purchase->type === AddonType::StudentCapacity) {
                $this->history->record($subscription, SubscriptionEventType::CapacityChanged, ['removed_places' => $purchase->units], $actor);
            }

            $this->engine->refreshRenewal($subscription, 'Add-on removed');
        });

        $this->audit->record('platform.subscription.addon_removed', $purchase, ['reason' => $reason, 'type' => $purchase->type->value, 'units' => $purchase->units], $school, $actor);
    }

    /** Records delivery of a training or onboarding service (platform only). */
    public function updateFulfilment(User $actor, School $school, SubscriptionAddon $purchase, FulfilmentStatus $status, ?string $notes): void
    {
        Gate::forUser($actor)->authorize('administer', [SchoolSubscription::class, $school]);

        $this->locks->run($school, function (?SchoolSubscription $subscription) use ($actor, $school, $purchase, $status, $notes) {
            $purchase = SubscriptionAddon::query()->forSchool($school)->whereKey($purchase->getKey())->lockForUpdate()->firstOrFail();

            if (! $purchase->type->isService() || $purchase->status !== SubscriptionAddonStatus::Active || $status === FulfilmentStatus::NotApplicable) {
                throw ValidationException::withMessages(['fulfilment_status' => 'Only paid training and onboarding services have a delivery status.']);
            }

            $previous = $purchase->fulfilment_status;
            $purchase->forceFill(['fulfilment_status' => $status, 'fulfilment_notes' => $notes])->save();
            $this->history->record($subscription, SubscriptionEventType::AddonFulfilment, ['subscription_addon' => $purchase->public_id, 'from' => $previous->value, 'to' => $status->value], $actor);
        });

        $this->audit->record('platform.subscription.addon_fulfilment', $purchase, ['status' => $status->value], $school, $actor);
    }
}

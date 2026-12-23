<?php

namespace App\Services\Subscriptions;

use App\Enums\Subscriptions\BillingFrequency;
use App\Models\Subscriptions\Addon;
use App\Models\Subscriptions\Price;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Support\Money;
use Illuminate\Validation\ValidationException;

/**
 * Finds the price that applies. Paid operations call require*(), which refuses an undefined price: a paid
 * subscription, renewal, upgrade or add-on can never start without a configured amount.
 */
class PriceResolver
{
    /**
     * @return array{money: Money, price: Price|null}|null
     */
    public function plan(SubscriptionPlan $plan, BillingFrequency $frequency, ?string $priceOverride = null): ?array
    {
        $currency = (string) config('subscriptions.currency');

        // Negotiated (Enterprise) amounts per billing period, set by the platform for plans with custom terms.
        if ($plan->has_custom_capacity && $priceOverride !== null) {
            return ['money' => Money::of($priceOverride, $currency), 'price' => null];
        }

        $price = $plan->currentPrice($frequency, $currency);

        return $price ? ['money' => $price->money(), 'price' => $price] : null;
    }

    /**
     * @return array{money: Money, price: Price|null}
     */
    public function requirePlan(SubscriptionPlan $plan, BillingFrequency $frequency, ?string $priceOverride = null, string $field = 'plan'): array
    {
        return $this->plan($plan, $frequency, $priceOverride) ?? throw ValidationException::withMessages([
            $field => "No {$frequency->label()} price is configured for the {$plan->name} plan yet. A paid subscription cannot start at an undefined price.",
        ]);
    }

    /** Price for the subscription's own plan, honouring its negotiated override. */
    public function requireForSubscription(SchoolSubscription $subscription, SubscriptionPlan $plan, BillingFrequency $frequency): array
    {
        $override = $plan->getKey() === $subscription->subscription_plan_id && $subscription->price_override !== null
            ? (string) $subscription->price_override
            : null;

        return $this->requirePlan($plan, $frequency, $override);
    }

    public function addon(Addon $addon, ?BillingFrequency $frequency): ?Money
    {
        return $addon->currentPrice($frequency)?->money();
    }

    public function requireAddon(Addon $addon, ?BillingFrequency $frequency): Money
    {
        return $this->addon($addon, $frequency) ?? throw ValidationException::withMessages([
            'addon' => "No price is configured for {$addon->name} yet. It cannot be purchased at an undefined price.",
        ]);
    }
}

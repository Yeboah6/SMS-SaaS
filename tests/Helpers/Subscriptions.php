<?php

use App\Contracts\Subscriptions\ActiveEnrolmentCounter;
use App\Contracts\Subscriptions\PaymentOutcomeReceiver;
use App\Enums\SchoolRole;
use App\Enums\Subscriptions\BillingFrequency;
use App\Models\Platform\School;
use App\Models\Subscriptions\Addon;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Models\User;
use App\Services\Subscriptions\AddonCatalogueService;
use App\Services\Subscriptions\Payments\FailedPayment;
use App\Services\Subscriptions\Payments\VerifiedPayment;
use App\Services\Subscriptions\PlanCatalogueService;
use App\Services\Subscriptions\SubscriptionService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\SubscriptionCatalogueSeeder;

/**
 * Phase 13.1. Sets a plan's storage allowance the way a platform administrator would (test amounts only: plans are
 * seeded without storage, and a school whose plan has no storage configured cannot upload files).
 */
function configurePlanStorage(string $code, ?int $mb): void
{
    inPlatform(fn () => app(PlanCatalogueService::class)->update(subscriptionAdmin(), planByCode($code), ['storage_quota_mb' => $mb]));
}

/**
 * Phase 13.1. Gives a school without a subscription what an upload needs: an active Starter subscription whose plan has
 * $mb of storage configured.
 */
function storageAllowance(School $school, int $mb = 100): SchoolSubscription
{
    seedPlans();
    pricePlan('starter', '300.00');
    configurePlanStorage('starter', $mb);

    return activeSubscription($school);
}

/** Seeds the approved catalogue (no prices) and returns the plans by code. */
function seedPlans(): array
{
    return inPlatform(function () {
        (new SubscriptionCatalogueSeeder)->run();

        return SubscriptionPlan::query()->with('features')->get()->keyBy('code')->all();
    });
}

function planByCode(string $code): SubscriptionPlan
{
    return inPlatform(fn () => SubscriptionPlan::query()->where('code', $code)->firstOrFail());
}

/** Configures prices the way a platform administrator would (test amounts only, never seeded). */
function pricePlan(string $code, ?string $monthly, ?string $termly = null): SubscriptionPlan
{
    $plan = planByCode($code);
    inPlatform(fn () => app(PlanCatalogueService::class)->setPrices(subscriptionAdmin(), $plan, ['monthly' => $monthly, 'termly' => $termly]));

    return $plan;
}

function priceAddon(string $code, array $amounts): Addon
{
    $addon = inPlatform(fn () => Addon::query()->where('code', $code)->firstOrFail());
    inPlatform(fn () => app(AddonCatalogueService::class)->setPrices(subscriptionAdmin(), $addon, $amounts));

    return $addon;
}

function subscriptionAdmin(): User
{
    if (! app()->bound('tests.subscription_admin')) {
        app()->instance('tests.subscription_admin', makePlatformUser());
    }

    return app('tests.subscription_admin');
}

/** A school member holding the Proprietor role (all school permissions, including subscription.manage). */
function schoolManager(School $school, SchoolRole $role = SchoolRole::Proprietor): User
{
    $user = User::factory()->create();
    joinSchool($user, $school, $role);

    return $user;
}

function subscriptionOf(School $school): ?SchoolSubscription
{
    return inPlatform(fn () => SchoolSubscription::query()->forSchool($school)->first());
}

function fakeActiveStudents(int $count): void
{
    app()->instance(ActiveEnrolmentCounter::class, new class($count) implements ActiveEnrolmentCounter
    {
        public function __construct(public int $count) {}

        public function isAvailable(): bool
        {
            return true;
        }

        public function activeCount(School $school): int
        {
            return $this->count;
        }
    });
}

function confirmPayment(SubscriptionBillingAction $action, ?string $amount = null, ?string $reference = null): SubscriptionBillingAction
{
    return app(PaymentOutcomeReceiver::class)->paymentSucceeded(new VerifiedPayment(
        $action->reference, 'test', $reference ?? 'PAY-'.$action->reference, Money::of($amount ?? (string) $action->amount, $action->currency), CarbonImmutable::now(),
    ));
}

function failPayment(SubscriptionBillingAction $action, string $eventId = 'evt-1', string $reason = 'Insufficient funds'): SubscriptionBillingAction
{
    return app(PaymentOutcomeReceiver::class)->paymentFailed(new FailedPayment($action->reference, 'test', $eventId, $reason, CarbonImmutable::now()));
}

/** Starts a paid subscription and confirms its first payment. */
function activeSubscription(School $school, string $plan = 'starter', BillingFrequency $frequency = BillingFrequency::Monthly): SchoolSubscription
{
    $action = inPlatform(fn () => app(SubscriptionService::class)->subscribe(subscriptionAdmin(), $school, planByCode($plan), $frequency));
    confirmPayment($action);

    return subscriptionOf($school);
}

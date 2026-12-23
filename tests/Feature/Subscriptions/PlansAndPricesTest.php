<?php

use App\Enums\PlatformRole;
use App\Enums\Subscriptions\BillingFrequency;
use App\Enums\Subscriptions\Feature;
use App\Models\Audit\PlatformAuditLog;
use App\Models\Subscriptions\Price;
use App\Models\Subscriptions\SubscriptionPeriod;
use App\Services\Subscriptions\PlanCatalogueService;
use App\Services\Subscriptions\PricingCalculator;
use App\Services\Subscriptions\SubscriptionService;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->plans = seedPlans();
    $this->admin = subscriptionAdmin();
    $this->catalogue = app(PlanCatalogueService::class);
});

it('seeds the four approved plans with their capacities and no prices', function () {
    expect(collect($this->plans)->map(fn ($p) => $p->base_student_capacity)->all())
        ->toBe(['starter' => 200, 'standard' => 500, 'professional' => 1000, 'enterprise' => null])
        ->and($this->plans['enterprise']->has_custom_capacity)->toBeTrue()
        ->and(inPlatform(fn () => Price::query()->count()))->toBe(0)
        ->and($this->plans['starter']->sms_allowance_per_term)->toBeNull();
});

it('allocates features cumulatively and keeps core modules in every plan', function () {
    $features = fn (string $code) => $this->plans[$code]->features->pluck('feature_key')->all();

    foreach (['starter', 'standard', 'professional', 'enterprise'] as $code) {
        expect($features($code))->toContain(Feature::CoreModules->value, Feature::StandardPortals->value);
    }

    expect($features('starter'))->not->toContain(Feature::AdvancedAnalytics->value)
        ->and($features('standard'))->toContain(Feature::AdvancedAnalytics->value, Feature::EnhancedGrading->value, Feature::Audit->value, Feature::ImportExport->value)
        ->and($features('standard'))->not->toContain(Feature::ApiAccess->value)
        ->and($features('professional'))->toContain(Feature::CustomReports->value, Feature::AdvancedAudit->value, Feature::Automation->value, Feature::ApiAccess->value, Feature::PrioritySupport->value)
        ->and($features('enterprise'))->toContain(Feature::MultiCampus->value, Feature::ServiceLevelAgreement->value);
});

it('creates and updates plans with an audit trail', function () {
    $plan = inPlatform(fn () => $this->catalogue->create($this->admin, ['code' => 'pilot', 'name' => 'Pilot', 'base_student_capacity' => 120]));

    expect($plan->is_active)->toBeFalse()
        ->and($plan->features()->pluck('feature_key')->all())->toContain(Feature::CoreModules->value);

    inPlatform(fn () => $this->catalogue->update($this->admin, $plan, ['name' => 'Pilot plan', 'base_student_capacity' => 150]));
    inPlatform(fn () => $this->catalogue->setActive($this->admin, $plan, true));

    expect($plan->refresh()->name)->toBe('Pilot plan')->and($plan->base_student_capacity)->toBe(150)->and($plan->is_active)->toBeTrue()
        ->and(inPlatform(fn () => PlatformAuditLog::whereIn('action', ['platform.plan.created', 'platform.plan.updated', 'platform.plan.activated'])->count()))->toBe(3);
});

it('activates and deactivates plans, and an inactive plan cannot be chosen', function () {
    inPlatform(fn () => $this->catalogue->setActive($this->admin, $this->plans['standard'], false));

    expect(fn () => inPlatform(fn () => app(SubscriptionService::class)->startTrial($this->admin, $this->fixture['bright'], planByCode('standard'))))
        ->toThrow(ValidationException::class);
});

it('derives the annual price from the monthly price with the 10% discount using decimal arithmetic', function () {
    pricePlan('starter', '450.00', '1650.50');
    $plan = planByCode('starter');

    expect($plan->currentPrice(BillingFrequency::Monthly)->amount)->toBe('450.00')
        ->and($plan->currentPrice(BillingFrequency::Termly)->amount)->toBe('1650.50')
        ->and($plan->currentPrice(BillingFrequency::Annual)->amount)->toBe('4860.00')
        ->and($plan->currentPrice(BillingFrequency::Annual)->is_derived)->toBeTrue();

    $calculator = app(PricingCalculator::class);
    // 0.1 + 0.2 style float traps: 33.33 x 12 x 0.9 = 359.964 -> 359.96 (half-up)
    expect($calculator->annualFromMonthly(Money::of('33.33', 'GHS'))->amount())->toBe('359.96')
        ->and($calculator->annualFromMonthly(Money::of('0.05', 'GHS'))->amount())->toBe('0.54');
});

it('keeps price history: a change supersedes the old row', function () {
    pricePlan('standard', '600.00');
    pricePlan('standard', '650.00');

    $prices = inPlatform(fn () => Price::query()->where('subscription_plan_id', planByCode('standard')->id)->where('billing_frequency', 'monthly')->orderBy('id')->get());

    expect($prices)->toHaveCount(2)
        ->and($prices[0]->superseded_at)->not->toBeNull()
        ->and($prices[1]->superseded_at)->toBeNull()
        ->and($prices[1]->amount)->toBe('650.00');
});

it('rejects zero, negative and malformed prices', function (string $amount) {
    expect(fn () => pricePlan('starter', $amount))->toThrow(Exception::class);
})->with(['0', '-5', 'abc', '1.2.3']);

it('refuses to start a paid subscription at an undefined price', function () {
    expect(fn () => inPlatform(fn () => app(SubscriptionService::class)->subscribe($this->admin, $this->fixture['bright'], planByCode('starter'), BillingFrequency::Monthly)))
        ->toThrow(ValidationException::class, 'No Monthly price is configured');
});

it('preserves the price and plan snapshot of a period after prices and plans change', function () {
    pricePlan('starter', '450.00');
    activeSubscription($this->fixture['bright']);
    pricePlan('starter', '500.00');
    inPlatform(fn () => $this->catalogue->update($this->admin, planByCode('starter'), ['name' => 'Starter (2027)']));

    $period = inPlatform(fn () => SubscriptionPeriod::query()->forSchool($this->fixture['bright'])->where('kind', 'paid')->first());

    expect($period->amount)->toBe('450.00')
        ->and($period->plan_snapshot['name'])->toBe('Starter')
        ->and(subscriptionOf($this->fixture['bright'])->price_amount)->toBe('450.00');
});

it('protects plans in use from destructive changes', function () {
    pricePlan('starter', '450.00');
    activeSubscription($this->fixture['bright']);
    $plan = planByCode('starter');

    expect(fn () => inPlatform(fn () => $this->catalogue->update($this->admin, $plan, ['base_student_capacity' => 100])))->toThrow(ValidationException::class)
        ->and(fn () => inPlatform(fn () => $this->catalogue->setFeatures($this->admin, $plan, [])))->not->toThrow(Exception::class);

    // Core features are always kept, so the empty list above removed nothing. Removing a granted extra feature is refused.
    $pro = planByCode('professional');
    inPlatform(fn () => $this->catalogue->update($this->admin, $plan, ['base_student_capacity' => 250]));
    expect($plan->refresh()->base_student_capacity)->toBe(250);

    pricePlan('professional', '900.00');
    activeSubscription($this->fixture['royal'], 'professional');
    expect(fn () => inPlatform(fn () => $this->catalogue->setFeatures($this->admin, $pro, [Feature::CoreModules->value])))->toThrow(ValidationException::class);
});

it('lets only administrators with platform.plans.manage change plans and prices', function () {
    $sales = makePlatformUser(PlatformRole::SalesAdministrator);

    expect(fn () => inPlatform(fn () => $this->catalogue->setPrices($sales, planByCode('starter'), ['monthly' => '1.00'])))->toThrow(AuthorizationException::class)
        ->and(fn () => inPlatform(fn () => $this->catalogue->create($sales, ['code' => 'x', 'name' => 'X', 'base_student_capacity' => 1])))->toThrow(AuthorizationException::class)
        ->and(inPlatform(fn () => Price::query()->count()))->toBe(0);
});

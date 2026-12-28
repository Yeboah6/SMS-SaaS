<?php

use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Enums\Subscriptions\BillingFrequency;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Models\Subscriptions\SubscriptionEvent;
use App\Services\Subscriptions\SubscriptionService;
use Illuminate\Support\Facades\Artisan;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->fixture = twoSchools();
    seedPlans();
    $this->bright = $this->fixture['bright'];
    $this->royal = $this->fixture['royal'];
    $this->platform = 'http://admin.platform.test/platform';
    $this->school = 'http://brightfuture.platform.test/school';
});

it('renders the platform subscription screens for platform users with subscriptions.view', function () {
    pricePlan('starter', '300.00');
    $subscription = activeSubscription($this->bright);
    $viewer = makePlatformUser(PlatformRole::SalesAdministrator);

    $this->actingAs($viewer)->get("{$this->platform}/subscriptions")
        ->assertInertia(fn (Assert $page) => $page->component('platform/subscriptions/index')->where('subscriptions.meta.total', 1)
            ->where('subscriptions.data.0.status', 'active')->where('counts.active', 1));
    $this->actingAs($viewer)->get("{$this->platform}/subscriptions/{$subscription->public_id}")
        ->assertInertia(fn (Assert $page) => $page->component('platform/subscriptions/show')->where('subscription.plan.code', 'starter')
            ->where('subscription.price.amount', '300.00')->where('can.manage', false)->has('billingActions', 1)->has('events'));
    $this->actingAs($viewer)->get("{$this->platform}/subscriptions/activity")
        ->assertInertia(fn (Assert $page) => $page->component('platform/subscriptions/activity')->where('events.meta.total', fn ($total) => $total >= 2));
    $this->actingAs($viewer)->get("{$this->platform}/plans")
        ->assertInertia(fn (Assert $page) => $page->component('platform/plans/index')->has('plans', 4)->where('can.manage', false));
    $this->actingAs($viewer)->get("{$this->platform}/addons")
        ->assertInertia(fn (Assert $page) => $page->component('platform/addons/index')->has('addons', 1));
});

it('shows plans without prices as unset rather than inventing amounts', function () {
    $this->actingAs(subscriptionAdmin())->get("{$this->platform}/plans")
        ->assertInertia(fn (Assert $page) => $page->component('platform/plans/index')
            ->where('plans.0.prices.monthly', null)->where('plans.0.prices.termly', null)->where('plans.0.prices.annual', null)->where('currency', 'GHS'));

    $starter = planByCode('starter');
    $this->actingAs(subscriptionAdmin())->get("{$this->platform}/plans/{$starter->public_id}")
        ->assertInertia(fn (Assert $page) => $page->component('platform/plans/show')->where('plan.prices.monthly', null)->has('priceHistory', 0)->where('can.manage', true));
});

it('filters the subscription list and rejects unknown filters', function () {
    pricePlan('starter', '300.00');
    activeSubscription($this->bright);
    inPlatform(fn () => app(SubscriptionService::class)->startTrial(subscriptionAdmin(), $this->royal, planByCode('standard')));
    $get = fn (string $query) => $this->actingAs(subscriptionAdmin())->get("{$this->platform}/subscriptions?{$query}");

    $get('status=trial')->assertInertia(fn (Assert $p) => $p->where('subscriptions.meta.total', 1)->where('subscriptions.data.0.school.name', 'Royal Academy'));
    $get('plan=starter')->assertInertia(fn (Assert $p) => $p->where('subscriptions.meta.total', 1)->where('subscriptions.data.0.school.name', 'Bright Future Academy'));
    $get('q=royal')->assertInertia(fn (Assert $p) => $p->where('subscriptions.meta.total', 1));
    $get('status=paid')->assertSessionHasErrors('status');
    $get('sort=price_override')->assertSessionHasErrors('sort');
});

it('keeps the platform subscription screens away from users without permission and from school hosts', function () {
    $nobody = makePlatformUser(PlatformRole::SupportAdministrator);
    $outsider = schoolManager($this->bright);

    // Support administrators have no subscription permission in the default role matrix.
    $this->actingAs($nobody)->get("{$this->platform}/subscriptions")->assertForbidden();
    $this->actingAs($nobody)->get("{$this->platform}/plans/create")->assertForbidden();
    $this->actingAs($outsider)->get("{$this->platform}/subscriptions")->assertForbidden();
    $this->actingAs(subscriptionAdmin())->get('http://brightfuture.platform.test/platform/subscriptions')->assertNotFound();
});

it('lets only catalogue managers change plans and prices over HTTP', function () {
    $starter = planByCode('starter');
    $viewer = makePlatformUser(PlatformRole::SalesAdministrator);

    $this->actingAs($viewer)->put("{$this->platform}/plans/{$starter->public_id}/prices", ['monthly' => '1.00'])->assertForbidden();
    expect(inPlatform(fn () => $starter->currentPrice(BillingFrequency::Monthly, 'GHS')))->toBeNull();

    $this->actingAs(subscriptionAdmin())->put("{$this->platform}/plans/{$starter->public_id}/prices", ['monthly' => '250.00', 'annual' => '1.00'])->assertSessionHasNoErrors();
    $this->actingAs(subscriptionAdmin())->get("{$this->platform}/plans/{$starter->public_id}")
        ->assertInertia(fn (Assert $page) => $page->where('plan.prices.monthly.amount', '250.00')->where('plan.prices.annual.amount', '2700.00')->where('plan.prices.annual.derived', true));
});

it('renders the school subscription page from the tenant context only', function () {
    pricePlan('starter', '300.00');
    activeSubscription($this->royal);
    $manager = schoolManager($this->bright);

    $this->actingAs($manager)->get("{$this->school}/subscription")
        ->assertInertia(fn (Assert $page) => $page->component('school/subscription/index')->where('subscription', null)->where('trialAvailable', true)
            ->where('paymentsAvailable', false)->where('can.manage', true)->has('plans', 3)->where('billingActions', []));

    $this->actingAs($manager)->post("{$this->school}/subscription/trial", ['plan' => planByCode('standard')->public_id])->assertSessionHasNoErrors();
    $this->actingAs($manager)->get("{$this->school}/subscription")
        ->assertInertia(fn (Assert $page) => $page->where('subscription.status', 'trial')->where('subscription.school.name', 'Bright Future Academy')->where('trialAvailable', false));

    expect(subscriptionOf($this->royal)->status->value)->toBe('active');
});

it('limits the school subscription page to members with subscription.view', function () {
    $teacher = schoolManager($this->bright, SchoolRole::Teacher);
    $accountant = schoolManager($this->bright, SchoolRole::Accountant);

    $this->actingAs($teacher)->get("{$this->school}/subscription")->assertForbidden();
    $this->actingAs($accountant)->get("{$this->school}/subscription")->assertInertia(fn (Assert $page) => $page->where('can.manage', false));
    $this->actingAs($accountant)->post("{$this->school}/subscription/trial", ['plan' => planByCode('starter')->public_id])->assertForbidden();
    expect(subscriptionOf($this->bright))->toBeNull();
});

it('ignores prices and terms posted by a school', function () {
    pricePlan('starter', '300.00');
    $manager = schoolManager($this->bright);

    $this->actingAs($manager)->post("{$this->school}/subscription", [
        'plan' => planByCode('starter')->public_id, 'billing_frequency' => 'monthly', 'price' => '1.00', 'amount' => '1.00', 'student_capacity' => 100000, 'status' => 'active',
    ])->assertSessionHasNoErrors();

    $subscription = subscriptionOf($this->bright);
    $action = inPlatform(fn () => SubscriptionBillingAction::query()->forSchool($this->bright)->firstOrFail());

    expect($subscription->status->value)->toBe('pending_payment')
        ->and($subscription->student_capacity_override)->toBeNull()
        ->and($action->amount)->toBe('300.00')
        ->and($action->status->value)->toBe('pending');
});

it('refuses a paid subscription while no price is configured', function () {
    $manager = schoolManager($this->bright);

    $this->actingAs($manager)->post("{$this->school}/subscription", ['plan' => planByCode('starter')->public_id, 'billing_frequency' => 'monthly'])
        ->assertSessionHasErrors('plan');

    expect(subscriptionOf($this->bright))->toBeNull();
});

it('shows subscription data on the platform school page and dashboard', function () {
    inPlatform(fn () => app(SubscriptionService::class)->startTrial(subscriptionAdmin(), $this->bright, planByCode('starter')));

    $this->actingAs(subscriptionAdmin())->get("{$this->platform}/schools/{$this->bright->public_id}")
        ->assertInertia(fn (Assert $page) => $page->where('subscription.available', true)->where('subscription.summary.status', 'trial'));
    $this->actingAs(subscriptionAdmin())->get("{$this->platform}/schools/{$this->royal->public_id}")
        ->assertInertia(fn (Assert $page) => $page->where('subscription.available', false)->where('subscription.canManage', true)->has('subscription.plans', 4));
    // Phase 14 replaced the "pending" revenue placeholder with real recurring revenue. A trial is not recurring
    // revenue, so with only a trial running nothing is counted and nothing is listed as unpriced.
    $this->actingAs(subscriptionAdmin())->get($this->platform)
        ->assertInertia(fn (Assert $page) => $page->where('subscriptions.trial', 1)->where('subscriptions.expired', 0)
            ->missing('pending')->where('revenue', ['currencies' => [], 'counted' => 0, 'unpriced' => 0])
            ->where('payments.review', 0));
});

it('runs the scheduled processor idempotently', function () {
    inPlatform(fn () => app(SubscriptionService::class)->startTrial(subscriptionAdmin(), $this->bright, planByCode('starter')));
    $this->travel(15)->days();

    expect(Artisan::call('subscriptions:process'))->toBe(0)
        ->and(subscriptionOf($this->bright)->status->value)->toBe('expired');

    $events = inPlatform(fn () => SubscriptionEvent::query()->count());
    expect(Artisan::call('subscriptions:process'))->toBe(0)
        ->and(inPlatform(fn () => SubscriptionEvent::query()->count()))->toBe($events)
        ->and(Artisan::call('subscriptions:process', ['--only' => ['nonsense']]))->not->toBe(0);
});

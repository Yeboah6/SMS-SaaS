<?php

use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Enums\Subscriptions\BillingFrequency;
use App\Enums\Subscriptions\SubscriptionStatus;
use App\Models\Audit\PlatformAuditLog;
use App\Models\Payments\Invoice;
use App\Models\Payments\Payment;
use App\Models\Payments\Refund;
use App\Models\Platform\School;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Services\Platform\PlatformAnalytics;
use App\Services\Subscriptions\AddonPurchaseService;
use App\Support\Spreadsheet\SpreadsheetReader;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Phase 14 platform analytics: MRR and ARR from the agreed prices of running subscriptions (unpriced ones left out,
| never estimated), collections from confirmed SaaS payments only (failed and pending payments, pending refunds,
| webhook deliveries and school fees never counted), permission-gated revenue, counts-only usage with the audited school
| page as drill-down, and audited exports of reports and of the activity log.
*/

const P14_PLATFORM = 'http://admin.platform.test/platform';

beforeEach(function () {
    $this->travelTo(now()->setDate(2027, 1, 15)->setTime(9, 0));
    $this->fixture = twoSchools();
    $this->bright = $this->fixture['bright'];
    $this->royal = $this->fixture['royal'];
    seedPlans();
    pricePlan('starter', '300.00', '800.00');
    $this->super = makePlatformUser(PlatformRole::SuperAdmin);
});

function p14Analytics(string $key, array $filters = [], ?array $page = null): array
{
    return inPlatform(function () use ($key, $filters, $page) {
        $analytics = app(PlatformAnalytics::class);

        return $analytics->run($analytics->reports()[$key], $filters, $page);
    });
}

function p14Mrr(): array
{
    return inPlatform(fn () => app(PlatformAnalytics::class)->mrrSummary());
}

/**
 * A SaaS payment as the payment services leave it, with its own billing request and invoice (every payment has one of
 * each). Test fixture only: no provider is called. The school needs a subscription.
 */
function p14Payment(School $school, string $purpose, string $amount, string $status, string $at = '2026-11-10 10:00:00', string $refunded = '0.00'): Payment
{
    return inPlatform(function () use ($school, $purpose, $amount, $status, $at, $refunded) {
        $subscription = subscriptionOf($school);
        $type = match ($purpose) {
            'initial_subscription' => 'new_subscription', 'renewal' => 'renewal', 'upgrade' => 'upgrade', 'reactivation' => 'reactivation', default => 'addon_purchase',
        };
        $action = (new SubscriptionBillingAction)->forceFill([
            'reference' => 'BA-T'.strtoupper(str()->random(10)), 'school_id' => $school->id, 'school_subscription_id' => $subscription->id, 'type' => $type,
            'currency' => 'GHS', 'amount' => $amount, 'description' => 'Test billing request',
            'payload' => $type === 'addon_purchase' ? [] : ['plan_id' => $subscription->subscription_plan_id, 'billing_frequency' => 'monthly'],
        ]);
        $action->save();
        // Saving the billing request issues its invoice (BillingActionObserver), as in the application.
        $invoice = Invoice::query()->where('subscription_billing_action_id', $action->id)->firstOrFail();
        $payment = (new Payment)->forceFill([
            'reference' => 'PAY-T'.strtoupper(str()->random(10)), 'school_id' => $school->id, 'school_subscription_id' => $subscription->id,
            'subscription_billing_action_id' => $action->id, 'invoice_id' => $invoice->id, 'purpose' => $purpose, 'description' => 'Test payment',
            'currency' => 'GHS', 'amount' => $amount, 'refunded_amount' => $refunded, 'status' => $status, 'provider' => 'paystack',
            'paid_at' => in_array($status, ['successful', 'partially_refunded', 'refunded'], true) ? $at : null,
            'created_at' => $at, 'updated_at' => $at,
        ]);
        $payment->save();

        return $payment;
    });
}

function p14Refund(Payment $payment, string $amount, string $status, ?string $processedAt): void
{
    inPlatform(fn () => (new Refund)->forceFill([
        'reference' => 'RF-T'.strtoupper(str()->random(8)), 'school_id' => $payment->school_id, 'payment_id' => $payment->id, 'provider' => 'paystack',
        'currency' => 'GHS', 'amount' => $amount, 'status' => $status, 'reason' => 'Test refund', 'processed_at' => $processedAt,
    ])->save());
}

function p14SetSubscription(School $school, array $attributes): void
{
    inPlatform(fn () => subscriptionOf($school)->forceFill($attributes)->save());
}

it('works out MRR and ARR from the agreed prices of running subscriptions only', function () {
    activeSubscription($this->bright);
    activeSubscription($this->royal, 'starter', BillingFrequency::Termly);
    $termly = BigDecimal::of('800.00')->dividedBy(BillingFrequency::Termly->months(), 6, RoundingMode::HalfUp);
    $mrr = BigDecimal::of('300.00')->plus($termly)->toScale(2, RoundingMode::HalfUp);

    expect(p14Mrr())->toBe(['currencies' => [['currency' => 'GHS', 'mrr' => (string) $mrr, 'arr' => (string) $mrr->multipliedBy(12)->toScale(2), 'atRisk' => '0.00']],
        'counted' => 2, 'unpriced' => 0]);

    // Past due still runs (and is at risk); a trial adds nothing; a subscription without an agreed price is left out.
    p14SetSubscription($this->royal, ['status' => SubscriptionStatus::PastDue]);
    expect(p14Mrr()['currencies'][0])->toMatchArray(['mrr' => (string) $mrr, 'atRisk' => (string) $termly->toScale(2, RoundingMode::HalfUp)]);

    p14SetSubscription($this->royal, ['status' => SubscriptionStatus::Trial]);
    expect(p14Mrr())->toMatchArray(['counted' => 1, 'unpriced' => 0])->and(p14Mrr()['currencies'][0]['mrr'])->toBe('300.00')
        ->and(p14Mrr()['currencies'][0]['arr'])->toBe('3600.00');

    p14SetSubscription($this->bright, ['price_amount' => null]);
    expect(p14Mrr())->toBe(['currencies' => [], 'counted' => 0, 'unpriced' => 1]);

    $report = p14Analytics('revenue-mrr');
    expect($report['rows'][0])->toMatchArray(['plan' => 'Starter', 'subscriptions' => 1, 'unpriced' => 1, 'mrr' => '0.00'])
        ->and(implode(' ', $report['notes']))->toContain('ARR = MRR × 12');
});

it('adds active recurring add-ons to MRR only once they are paid for', function () {
    activeSubscription($this->bright);
    $addon = priceAddon('student-capacity-50', ['monthly' => '40.00']);
    $manager = schoolManager($this->bright, SchoolRole::Proprietor);
    $purchase = inSchool($this->bright, fn () => app(AddonPurchaseService::class)->request($manager, $this->bright, $addon, 2));

    expect(p14Mrr()['currencies'][0]['mrr'])->toBe('300.00');

    confirmPayment(inPlatform(fn () => SubscriptionBillingAction::query()->forSchool($this->bright)->findOrFail($purchase->billing_action_id)));
    // 300.00 plan + 2 × 40.00 add-on per month (the prorated first charge is a collection, not the run-rate).
    expect(p14Mrr()['currencies'][0]['mrr'])->toBe('380.00');
});

it('counts confirmed SaaS payments by purpose, less processed refunds, and nothing else', function () {
    activeSubscription($this->bright);
    activeSubscription($this->royal);
    $subscription = p14Payment($this->bright, 'initial_subscription', '300.00', 'successful');
    $refunded = p14Payment($this->royal, 'renewal', '800.00', 'refunded', refunded: '800.00');
    p14Payment($this->bright, 'storage', '50.00', 'successful');
    $topUp = p14Payment($this->bright, 'sms_topup', '20.00', 'partially_refunded', refunded: '5.00');
    p14Payment($this->royal, 'renewal', '800.00', 'failed');
    p14Payment($this->bright, 'upgrade', '120.00', 'cancelled');
    p14Payment($this->royal, 'reactivation', '100.00', 'pending');
    p14Refund($refunded, '800.00', 'processed', '2026-11-20 10:00:00');
    p14Refund($subscription, '30.00', 'pending', null);
    p14Refund($topUp, '5.00', 'processed', '2026-12-02 10:00:00');

    // Webhook deliveries (retries included) are a log, never revenue.
    foreach (['evt-1', 'evt-1-retry', 'evt-2'] as $key) {
        DB::table('payment_webhook_events')->insert(['provider' => 'paystack', 'dedupe_key' => $key, 'event_type' => 'charge.success', 'reference' => $subscription->reference,
            'signature_valid' => true, 'status' => 'processed', 'received_at' => '2026-11-10 10:00:01', 'created_at' => now(), 'updated_at' => now()]);
    }

    $november = p14Analytics('revenue-collections', ['from' => '2026-11-01', 'to' => '2026-11-30']);
    expect($november['rows'])->toHaveCount(1)
        ->and($november['rows'][0])->toMatchArray(['month' => 'Nov 2026', 'currency' => 'GHS', 'payments' => 4, 'subscription' => '1100.00',
            'recurring' => '50.00', 'oneTime' => '20.00', 'refunds' => '800.00', 'net' => '370.00', 'failed' => 2]);

    $december = p14Analytics('revenue-collections', ['from' => '2026-12-01', 'to' => '2026-12-31']);
    expect($december['rows'][0])->toMatchArray(['payments' => 0, 'refunds' => '5.00', 'net' => '-5.00']);

    $this->actingAs($this->super)->get(P14_PLATFORM.'/analytics/revenue-collections?from=2026-11-01&to=2026-11-30')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('platform/analytics/show')->where('result.rows.0.net', '370.00'));

    $byPlan = collect(p14Analytics('revenue-by-plan', ['from' => '2026-11-01', 'to' => '2026-11-30'])['rows']);
    expect($byPlan->pluck('kind')->unique()->sort()->values()->all())->toBe(['One-time add-on or service', 'Recurring add-on', 'Subscription'])
        ->and($byPlan->sum('payments'))->toBe(4)
        ->and($byPlan->firstWhere('kind', 'Subscription'))->toMatchArray(['item' => 'Starter', 'frequency' => 'Monthly', 'payments' => 2, 'gross' => '1100.00', 'refunded' => '800.00', 'net' => '300.00']);
});

it('reads no school fee or other school records for SaaS revenue', function () {
    DB::flushQueryLog();
    DB::enableQueryLog();

    foreach (['revenue-mrr', 'revenue-collections', 'revenue-by-plan', 'revenue-outstanding', 'revenue-refunds', 'revenue-gateway'] as $key) {
        p14Analytics($key, [], ['page' => 1, 'perPage' => 50]);
    }

    $sql = collect(DB::getQueryLog())->pluck('query')->implode("\n");
    DB::disableQueryLog();

    expect($sql)->toContain('`payments`')->not->toContain('fee_payments')->not->toContain('fee_invoices')->not->toContain('fee_refunds')
        ->not->toContain('`students`');
});

it('shows revenue only to users with billing access and never lets school users in', function () {
    activeSubscription($this->bright);
    $sales = makePlatformUser(PlatformRole::SalesAdministrator);
    $billing = makePlatformUser(PlatformRole::BillingAdministrator);
    $support = makePlatformUser(PlatformRole::SupportAdministrator);

    $this->actingAs($support)->get(P14_PLATFORM.'/analytics')->assertForbidden();

    $this->actingAs($sales)->get(P14_PLATFORM.'/analytics')->assertOk()->assertInertia(fn (Assert $page) => $page->component('platform/analytics/index')
        ->where('headline.revenue', null)
        ->where('categories', fn ($c) => collect($c)->pluck('key')->doesntContain('revenue')));
    $this->actingAs($sales)->get(P14_PLATFORM.'/analytics/schools-status')->assertOk();
    $this->actingAs($sales)->get(P14_PLATFORM.'/analytics/revenue-mrr')->assertForbidden();
    $this->actingAs($sales)->get(P14_PLATFORM.'/analytics/revenue-mrr/export?format=csv')->assertForbidden();
    $this->actingAs($sales)->get(P14_PLATFORM.'/analytics/usage-sms')->assertForbidden();

    $this->actingAs($billing)->get(P14_PLATFORM.'/analytics')->assertInertia(fn (Assert $page) => $page->where('headline.revenue.currencies.0.mrr', '300.00'));
    $this->actingAs($billing)->get(P14_PLATFORM.'/analytics/revenue-mrr')->assertOk();
    $this->actingAs($this->super)->get(P14_PLATFORM.'/analytics/no-such-report')->assertNotFound();
    $this->actingAs($this->super)->get(P14_PLATFORM.'/analytics/revenue-collections?from=2027-02-01&to=2027-01-01')->assertSessionHasErrors('to');

    $owner = schoolManager($this->bright, SchoolRole::Proprietor);
    $this->actingAs($owner)->get(P14_PLATFORM.'/analytics')->assertForbidden();
    $this->actingAs($this->super)->get('http://brightfuture.platform.test/platform/analytics')->assertNotFound();
});

it('shows usage as counts per school, with the audited school page as the only drill-down', function () {
    activeSubscription($this->bright);
    $manager = schoolManager($this->bright, SchoolRole::Proprietor);
    $class = makeClass($this->bright, 'Basic 1');
    admitStudent($this->bright, $manager, $class, currentYear($this->bright), ['first_name' => 'Abena', 'last_name' => 'Privateson']);

    $usage = p14Analytics('usage-schools', [], ['page' => 1, 'perPage' => 50]);
    $bright = collect($usage['rows'])->firstWhere('school', 'Bright Future Academy');

    expect($bright)->toMatchArray(['link' => "/platform/schools/{$this->bright->public_id}", 'students' => 1, 'quota' => 'Not configured'])
        ->and(json_encode($usage))->not->toContain('Abena')->not->toContain('Privateson');

    $headline = inPlatform(fn () => app(PlatformAnalytics::class)->headline($this->super));
    expect($headline['activeStudents'])->toBe(1);
});

it('replaces the dashboard placeholders with real recurring revenue and active students', function () {
    activeSubscription($this->bright);

    $this->actingAs($this->super)->get(P14_PLATFORM)->assertOk()->assertInertia(fn (Assert $page) => $page->component('platform/dashboard')
        ->where('revenue.currencies.0.mrr', '300.00')->where('revenue.counted', 1)
        ->where('students.active', 0)
        ->missing('pending'));
    $this->actingAs(makePlatformUser(PlatformRole::SupportAdministrator))->get(P14_PLATFORM)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('revenue', null));
});

it('exports analytics reports and records each export', function () {
    activeSubscription($this->bright);

    $csv = $this->actingAs($this->super)->get(P14_PLATFORM.'/analytics/revenue-mrr/export?format=csv')->assertOk()->assertDownload();
    $rows = SpreadsheetReader::read($csv->baseResponse->getFile()->getPathname(), 'csv', 1000);
    $flat = collect($rows)->map(fn ($r) => implode('|', $r))->implode("\n");
    expect($flat)->toContain('MRR and ARR')->toContain('Every school on the platform')
        ->and(collect($rows)->first(fn ($r) => ($r[0] ?? null) === 'Starter'))->toMatchArray([1 => 'Monthly', 2 => 'GHS']);

    $pdf = $this->actingAs($this->super)->get(P14_PLATFORM.'/analytics/schools-growth/export?format=pdf')->assertOk();
    expect(str_starts_with($pdf->getContent(), '%PDF'))->toBeTrue();

    $logs = inPlatform(fn () => PlatformAuditLog::query()->where('action', 'platform.analytics.exported')->get());
    expect($logs)->toHaveCount(2)->and($logs->pluck('metadata.report')->all())->toBe(['revenue-mrr', 'schools-growth'])
        ->and(json_encode($logs->first()->metadata))->not->toContain('300.00');
});

it('exports the platform activity log only with platform.activity.export, and records the export', function () {
    $this->actingAs($this->super)->post(P14_PLATFORM."/schools/{$this->bright->public_id}/suspend", ['reason' => 'Unpaid invoices']);

    $response = $this->actingAs($this->super)->get(P14_PLATFORM."/activity/export?format=csv&school={$this->bright->public_id}")->assertOk()->assertDownload();
    $flat = collect(SpreadsheetReader::read($response->baseResponse->getFile()->getPathname(), 'csv', 1000))->map(fn ($r) => implode('|', $r))->implode("\n");
    expect($flat)->toContain('Date and time|Done by|Action|School|Record|Details|IP address|Client')->toContain('Unpaid invoices')
        ->toContain('Bright Future Academy');

    $saas = makePlatformUser(PlatformRole::SaasAdministrator);
    $this->actingAs($saas)->get(P14_PLATFORM.'/activity')->assertOk()->assertInertia(fn (Assert $page) => $page->where('canExport', false)
        ->where('schools', fn ($s) => collect($s)->pluck('value')->contains($this->bright->public_id))
        ->where('actors', fn ($a) => collect($a)->pluck('value')->contains((string) $this->super->id)));
    $this->actingAs($saas)->get(P14_PLATFORM.'/activity/export?format=csv')->assertForbidden();

    config(['reports.export_max_rows' => 1]);
    $this->actingAs($this->super)->get(P14_PLATFORM.'/activity/export?format=csv')->assertSessionHasErrors('format');

    expect(inPlatform(fn () => PlatformAuditLog::query()->where('action', 'platform.activity.exported')->count()))->toBe(1);
});

it('keeps the usage report to a fixed number of queries as schools are added', function () {
    $count = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        p14Analytics('usage-schools', [], ['page' => 1, 'perPage' => 50]);
        p14Analytics('subscriptions-capacity', [], ['page' => 1, 'perPage' => 50]);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    activeSubscription($this->bright);
    activeSubscription($this->royal);
    $before = $count();

    foreach (range(1, 3) as $n) {
        activeSubscription(inPlatform(fn () => School::factory()->create(['name' => "Extra School {$n}"])));
    }

    expect($count())->toBe($before);
});

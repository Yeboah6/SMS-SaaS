<?php

use App\Enums\AcademicStatus;
use App\Enums\PlatformRole;
use App\Enums\Subscriptions\AddonType;
use App\Enums\Subscriptions\SmsTransactionType;
use App\Exceptions\Tenancy\TenantViolationException;
use App\Models\Academic\AcademicTerm;
use App\Models\Audit\PlatformAuditLog;
use App\Models\Subscriptions\SmsWalletTransaction;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Services\Sms\SmsSettings;
use App\Services\Subscriptions\AddonCatalogueService;
use App\Services\Subscriptions\PlanCatalogueService;
use App\Services\Subscriptions\SmsAllowanceService;
use App\Services\Subscriptions\SmsWalletService;
use App\Services\Subscriptions\SubscriptionService;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Phase 13: the SMS wallet. Credits come only from the term allowance, verified top-up payments and audited platform
| adjustments; schools can read their wallet but have no way to change it. Unused allowance follows the platform policy:
| Phase 13.1 makes "term_end" the default (confirmed commercial policy); "carry_over" stays available.
*/

const PLATFORM_SMS = 'http://admin.platform.test/platform/sms';

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->bright = $this->fixture['bright'];
    $this->royal = $this->fixture['royal'];
    seedPlans();
    pricePlan('starter', '300.00');
    inPlatform(fn () => app(PlanCatalogueService::class)->update(subscriptionAdmin(), planByCode('starter'), ['sms_allowance_per_term' => 500]));
    $this->term = $this->fixture['brightTerm'];
    // Term 1 runs until Friday 8 January 2027 (the tests start on the 5th).
    inPlatform(fn () => $this->term->forceFill(['status' => AcademicStatus::Active, 'start_date' => '2026-09-07', 'end_date' => '2027-01-08'])->save());
    $this->travelTo(now()->setDate(2027, 1, 5)->setTime(9, 0));
    $this->proprietor = schoolManager($this->bright);
});

function nextTerm($test): AcademicTerm
{
    return inPlatform(function () use ($test) {
        $test->term->forceFill(['status' => AcademicStatus::Closed])->save();

        return AcademicTerm::factory()->for($test->fixture['brightYear'])->active()->create(['term_number' => 2, 'name' => 'Term 2', 'start_date' => '2027-01-05', 'end_date' => '2027-04-01']);
    });
}

function spend($school, int $credits): void
{
    inPlatform(fn () => app(SmsWalletService::class)->consume($school, $credits, ['reference' => 'test-spend:'.Str::random(8), 'description' => 'Test use']));
}

it('expires what is left of a term\'s allowance by default when the term is closed, once, and never purchased credits', function () {
    expect(config('sms.defaults.allowance_expiry'))->toBe('term_end')
        ->and(inPlatform(fn () => app(SmsSettings::class)->get('allowance_expiry')))->toBe('term_end');

    activeSubscription($this->bright);
    $this->artisan('subscriptions:allocate-sms')->assertSuccessful();
    spend($this->bright, 100);
    smsCredits($this->bright, 50);

    // While the term is running nothing expires.
    $this->artisan('subscriptions:allocate-sms')->assertSuccessful();
    expect(smsWallet($this->bright)['balance'])->toBe(450);

    // The school closes term 1 and starts term 2: what is left of term 1's allowance expires before term 2's is given.
    nextTerm($this);
    $this->artisan('subscriptions:allocate-sms')->assertSuccessful();
    $this->artisan('subscriptions:allocate-sms')->assertSuccessful();

    $wallet = smsWallet($this->bright);
    $expiry = inSchool($this->bright, fn () => SmsWalletTransaction::query()->where('type', SmsTransactionType::Expiry->value)->get());

    expect($expiry)->toHaveCount(1)
        ->and($expiry->first()->credits)->toBe(-400)
        ->and($expiry->first()->included_credits)->toBe(-400)
        ->and($wallet['includedRemaining'])->toBe(500)
        ->and($wallet['purchasedRemaining'])->toBe(50)
        ->and($wallet['balance'])->toBe(550)
        ->and($wallet['ledgerTotal'])->toBe($wallet['balance'])
        ->and(inPlatform(fn () => PlatformAuditLog::query()->where('action', 'platform.subscription.sms_allowance_expired')->count()))->toBe(1);

    // Expiring the same allowance again changes nothing.
    $allowance = inSchool($this->bright, fn () => SmsWalletTransaction::query()->where('type', SmsTransactionType::Allowance->value)->where('academic_term_id', $this->term->id)->sole());
    inPlatform(fn () => app(SmsWalletService::class)->expireAllowance($this->bright, $allowance));
    expect(smsWallet($this->bright)['balance'])->toBe(550)
        ->and(inSchool($this->bright, fn () => SmsWalletTransaction::query()->where('type', SmsTransactionType::Expiry->value)->count()))->toBe(1);
});

it('expires an allowance after the term\'s end date even when the term was not closed, school by school, from the daily job', function () {
    activeSubscription($this->bright);
    activeSubscription($this->royal);
    $royalTerm = $this->fixture['royalTerm'];
    inPlatform(fn () => $royalTerm->forceFill(['status' => AcademicStatus::Active, 'start_date' => '2026-09-07', 'end_date' => '2027-04-01'])->save());

    // The daily job (01:30) runs in the platform context and handles every school in its own wallet.
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'subscriptions:allocate-sms'));
    expect($event)->not->toBeNull()->and($event->expression)->toBe('30 1 * * *');

    $this->artisan('subscriptions:allocate-sms')->assertSuccessful();
    spend($this->bright, 100);
    smsCredits($this->bright, 50);
    smsCredits($this->royal, 30);

    // 8 January is term 1's last day: still running.
    $this->travelTo(now()->setDate(2027, 1, 8)->setTime(1, 30));
    $this->artisan('subscriptions:allocate-sms')->assertSuccessful();
    expect(smsWallet($this->bright)['balance'])->toBe(450);

    // The next night it has ended, although the school has not closed it yet.
    $this->travelTo(now()->setDate(2027, 1, 9)->setTime(1, 30));
    $this->artisan('subscriptions:allocate-sms')->assertSuccessful();
    $this->artisan('subscriptions:allocate-sms')->assertSuccessful();

    $bright = smsWallet($this->bright);
    $royal = smsWallet($this->royal);
    expect($bright['balance'])->toBe(50)
        ->and($bright['includedRemaining'])->toBe(0)
        ->and($bright['purchasedRemaining'])->toBe(50)
        ->and($bright['expired'])->toBe(400)
        ->and($bright['ledgerTotal'])->toBe(50)
        // Royal's term is still running: its allowance and purchased credits are untouched.
        ->and($royal['balance'])->toBe(530)
        ->and($royal['includedRemaining'])->toBe(500)
        ->and($royal['expired'])->toBe(0)
        ->and(inPlatform(fn () => SmsWalletTransaction::query()->where('type', SmsTransactionType::Expiry->value)->pluck('school_id')->all()))->toBe([$this->bright->id])
        ->and(app(SchoolContext::class)->hasSchool())->toBeFalse();

    // A term that has ended gives no (new) allowance, even while it is still marked as running.
    expect(inPlatform(fn () => app(SmsAllowanceService::class)->allocate($this->bright, $this->term)))->toBe('term_ended')
        ->and(inSchool($this->bright, fn () => SmsWalletTransaction::query()->where('type', SmsTransactionType::Allowance->value)->count()))->toBe(1);
});

it('carries an unused allowance over when the platform chooses carry-over', function () {
    smsPolicy(['allowance_expiry' => 'carry_over']);
    activeSubscription($this->bright);
    $this->artisan('subscriptions:allocate-sms')->assertSuccessful();
    spend($this->bright, 100);
    smsCredits($this->bright, 50);

    nextTerm($this);
    $this->artisan('subscriptions:allocate-sms')->assertSuccessful();
    $this->artisan('subscriptions:allocate-sms')->assertSuccessful();

    $wallet = smsWallet($this->bright);
    expect($wallet['balance'])->toBe(950)
        ->and($wallet['includedRemaining'])->toBe(900)
        ->and($wallet['purchasedRemaining'])->toBe(50)
        ->and($wallet['expired'])->toBe(0)
        ->and($wallet['ledgerTotal'])->toBe($wallet['balance']);
});

it('gives trials the allowance only when the platform policy says so, and nothing without access', function () {
    inSchool($this->bright, fn () => app(SubscriptionService::class)->startTrial($this->proprietor, $this->bright, planByCode('starter')));

    smsPolicy(['allowance_during_trial' => false]);
    expect(inPlatform(fn () => app(SmsAllowanceService::class)->allocate($this->bright, $this->term)))->toBe('trial_excluded');

    smsPolicy(['allowance_during_trial' => true]);
    expect(inPlatform(fn () => app(SmsAllowanceService::class)->allocate($this->bright, $this->term)))->toBe('allocated')
        ->and(smsWallet($this->bright)['includedRemaining'])->toBe(500);

    // A term of another school never gives this school an allowance.
    expect(inPlatform(fn () => app(SmsAllowanceService::class)->allocate($this->bright, $this->fixture['royalTerm'])))->toBe('not_entitled');
});

it('lets platform SMS managers adjust a wallet once per request, with a reason, without overdrawing it, audited', function () {
    activeSubscription($this->bright);
    $url = PLATFORM_SMS.'/schools/'.$this->bright->public_id;
    $key = (string) Str::uuid();

    $this->actingAs(smsAdmin())->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->component('platform/sms/school')->where('wallet.balance', 0));

    $this->actingAs(smsAdmin())->post($url.'/adjust', ['credits' => 40, 'bucket' => 'purchased', 'reason' => '', 'key' => $key])->assertSessionHasErrors('reason');
    $this->actingAs(smsAdmin())->post($url.'/adjust', ['credits' => 0, 'bucket' => 'purchased', 'reason' => 'Goodwill credit', 'key' => $key])->assertSessionHasErrors('credits');
    $this->actingAs(smsAdmin())->post($url.'/adjust', ['credits' => 40, 'bucket' => 'purchased', 'reason' => 'Goodwill credit', 'key' => $key])->assertSessionHasNoErrors();
    // The same request again (double click, resubmitted form) changes nothing.
    $this->actingAs(smsAdmin())->post($url.'/adjust', ['credits' => 40, 'bucket' => 'purchased', 'reason' => 'Goodwill credit', 'key' => $key])->assertSessionHasNoErrors();
    // A correction may not take the wallet below zero.
    $this->actingAs(smsAdmin())->post($url.'/adjust', ['credits' => -41, 'bucket' => 'purchased', 'reason' => 'Correction', 'key' => (string) Str::uuid()])->assertSessionHasErrors();

    expect(smsWallet($this->bright)['balance'])->toBe(40)
        ->and(inSchool($this->bright, fn () => SmsWalletTransaction::query()->where('type', SmsTransactionType::Adjustment->value)->count()))->toBe(1)
        ->and(smsWallet($this->royal)['balance'])->toBe(0);

    $log = inPlatform(fn () => PlatformAuditLog::query()->where('action', 'platform.sms.wallet_adjusted')->sole());
    expect($log->metadata['credits'])->toBe(40)->and($log->metadata['reason'])->toBe('Goodwill credit')->and($log->metadata['balance_after'])->toBe(40);

    // Viewing is not adjusting.
    $billing = makePlatformUser(PlatformRole::BillingAdministrator);
    $this->actingAs($billing)->get($url)->assertOk();
    $this->actingAs($billing)->post($url.'/adjust', ['credits' => 40, 'bucket' => 'purchased', 'reason' => 'Goodwill credit', 'key' => (string) Str::uuid()])->assertForbidden();
    expect(smsWallet($this->bright)['balance'])->toBe(40);
});

it('gives schools no way to change their own wallet or grant themselves an allowance', function () {
    activeSubscription($this->bright);

    foreach (['post', 'put', 'patch'] as $method) {
        $this->actingAs($this->proprietor)->{$method}(BRIGHT_SCHOOL.'/sms', ['balance' => 1000, 'credits' => 1000])->assertStatus(405);
    }

    $this->actingAs($this->proprietor)->post(BRIGHT_SCHOOL.'/sms/adjust', ['credits' => 1000])->assertNotFound();
    $this->actingAs($this->proprietor)->post(BRIGHT_SCHOOL.'/sms/allowance', [])->assertNotFound();
    // The platform pages are not reachable from a school account, on either host.
    $this->actingAs($this->proprietor)->post(PLATFORM_SMS.'/schools/'.$this->bright->public_id.'/adjust', ['credits' => 1000, 'bucket' => 'purchased', 'reason' => 'Mine now', 'key' => (string) Str::uuid()])->assertForbidden();
    $this->actingAs($this->proprietor)->get(PLATFORM_SMS.'/schools/'.$this->bright->public_id)->assertForbidden();
    // A service call made by a school member is refused as well.
    expect(fn () => inSchool($this->bright, fn () => app(SmsWalletService::class)->adjust($this->proprietor, $this->bright, 1000, true, 'Mine')))
        ->toThrow(AuthorizationException::class);

    expect(smsWallet($this->bright)['balance'])->toBe(0);
});

it('credits a top-up only after the payment is verified, once, and never on a browser redirect or a failed payment', function () {
    activeSubscription($this->bright);
    $addon = inPlatform(function () {
        $catalogue = app(AddonCatalogueService::class);
        $addon = $catalogue->create(subscriptionAdmin(), ['code' => 'sms-500', 'name' => 'SMS 500', 'type' => AddonType::SmsCredits->value, 'unit_quantity' => 500]);
        $catalogue->setPrices(subscriptionAdmin(), $addon, ['one_time' => '50.00']);
        $catalogue->setActive(subscriptionAdmin(), $addon, true);
        SubscriptionPlan::all()->each(fn ($plan) => $plan->addons()->syncWithoutDetaching([$addon->id]));

        return $addon->refresh();
    });

    $this->actingAs($this->proprietor)->get(BRIGHT_SCHOOL.'/sms')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('school/sms/index')->has('topUpAddons', 1)->where('topUpAddons.0.publicId', $addon->public_id));

    $this->actingAs($this->proprietor)->post(BRIGHT_SCHOOL.'/subscription/addons', ['addon' => $addon->public_id, 'quantity' => 2, 'school_id' => $this->royal->id])->assertSessionHasNoErrors();
    $action = inPlatform(fn () => SubscriptionBillingAction::query()->forSchool($this->bright)->latest('id')->firstOrFail());
    expect($action->amount)->toBe('100.00')
        ->and(inPlatform(fn () => SubscriptionBillingAction::query()->forSchool($this->royal)->where('type', $action->type->value)->count()))->toBe(0);

    // Landing on the pages after a checkout says nothing about the payment.
    $this->actingAs($this->proprietor)->get(BRIGHT_SCHOOL.'/sms?status=success&reference='.$action->reference)->assertOk();
    $this->actingAs($this->proprietor)->get(BRIGHT_SCHOOL.'/addons?payment=successful')->assertOk();
    expect(smsWallet($this->bright)['balance'])->toBe(0);

    failPayment($action);
    expect(smsWallet($this->bright)['balance'])->toBe(0);

    confirmPayment($action);
    confirmPayment($action);
    $wallet = smsWallet($this->bright);
    expect($wallet['purchased'])->toBe(1000)->and($wallet['balance'])->toBe(1000)->and($wallet['includedRemaining'])->toBe(0)
        ->and(inSchool($this->bright, fn () => SmsWalletTransaction::query()->where('type', SmsTransactionType::TopUp->value)->count()))->toBe(1);
});

it('keeps the ledger and the balance consistent, refuses negative balances, and finds wallets that disagree', function () {
    activeSubscription($this->bright);
    smsCredits($this->bright, 5);

    expect(fn () => spend($this->bright, 6))->toThrow(ValidationException::class)
        // The database refuses a negative balance even if code tried.
        ->and(fn () => inPlatform(fn () => DB::table('sms_wallets')->where('school_id', $this->bright->id)->update(['balance' => -1])))->toThrow(QueryException::class)
        ->and(inPlatform(fn () => app(SmsWalletService::class)->inconsistent()))->toBe([]);

    // A wallet changed outside the ledger is reported by the platform reconciliation, never "fixed" silently.
    inPlatform(fn () => DB::table('sms_wallets')->where('school_id', $this->bright->id)->update(['balance' => 9]));
    $found = inPlatform(fn () => app(SmsWalletService::class)->inconsistent());

    expect($found)->toHaveCount(1)->and($found[0]['school_id'])->toBe($this->bright->id)
        ->and(fn () => inSchool($this->bright, fn () => app(SmsWalletService::class)->inconsistent()))->toThrow(TenantViolationException::class);

    $this->actingAs(smsAdmin())->get(PLATFORM_SMS.'/reconciliation')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('platform/sms/reconciliation')->has('wallets', 1));
});

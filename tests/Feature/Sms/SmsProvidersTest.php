<?php

use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Models\Audit\PlatformAuditLog;
use App\Models\Sms\SmsProvider;
use App\Services\Sms\Data\SmsPayload;
use App\Services\Sms\Data\SmsProviderConfig;
use App\Services\Sms\Providers\FakeSmsProvider;
use App\Services\Sms\SmsDispatcher;
use App\Services\Sms\SmsProviderManager;
use App\Services\Sms\SmsProviderService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Phase 13: SMS provider configuration. Only the fake adapter exists (no live provider was chosen); it sends nothing.
| Credentials are write-only: stored encrypted, shown masked, never in a page, a log or the audit trail.
*/

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->platform = 'http://admin.platform.test/platform';
});

it('stores provider credentials encrypted and never returns them to the browser, the log or the audit trail', function () {
    Log::spy();

    $this->actingAs(smsAdmin())->post($this->platform.'/sms/providers', [
        'driver' => 'fake', 'name' => 'Sandbox', 'sender_id' => 'SCHOOL', 'endpoint' => '', 'timeout_seconds' => 10, 'max_attempts' => 3,
        'retry_backoff_seconds' => 30, 'delivery_reports_enabled' => true,
        'credentials' => ['api_key' => TEST_SMS_API_KEY], 'webhook_secret' => TEST_SMS_WEBHOOK_SECRET,
    ])->assertSessionHasNoErrors()->assertRedirect();

    $provider = inPlatform(fn () => SmsProvider::query()->sole());
    $raw = DB::table('sms_providers')->where('id', $provider->id)->first();

    // Encrypted at rest: the raw columns do not contain the secrets; the model decrypts them for the adapter only.
    expect($raw->credentials)->not->toContain(TEST_SMS_API_KEY)
        ->and($raw->webhook_secret)->not->toContain(TEST_SMS_WEBHOOK_SECRET)
        ->and($provider->credentials['api_key'])->toBe(TEST_SMS_API_KEY)
        ->and($provider->toArray())->not->toHaveKeys(['credentials', 'webhook_secret'])
        // Switched off until an operator switches it on: nothing is selected automatically.
        ->and($provider->is_active)->toBeFalse()->and($provider->is_default)->toBeFalse();

    $page = $this->actingAs(smsAdmin())->get($this->platform.'/sms/providers/'.$provider->public_id)->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('platform/sms/providers/show')
            ->where('provider.credentials.0.value', '••••0001')->where('provider.webhookSecret', '••••0001'));
    expect($page->getContent())->not->toContain(TEST_SMS_API_KEY)->not->toContain(TEST_SMS_WEBHOOK_SECRET);

    $audit = inPlatform(fn () => PlatformAuditLog::query()->where('action', 'platform.sms.provider_created')->sole());
    expect(json_encode($audit->metadata))->not->toContain(TEST_SMS_API_KEY)->not->toContain(TEST_SMS_WEBHOOK_SECRET)
        ->and($audit->metadata['fields'])->toContain('credentials.api_key', 'webhook_secret');

    // A blank credential keeps the stored one; a change is audited by field name only.
    $this->actingAs(smsAdmin())->patch($this->platform.'/sms/providers/'.$provider->public_id, [
        'name' => 'Sandbox', 'sender_id' => 'SCHOOL', 'timeout_seconds' => 10, 'max_attempts' => 3, 'retry_backoff_seconds' => 30,
        'delivery_reports_enabled' => true, 'credentials' => ['api_key' => ''], 'webhook_secret' => '',
    ])->assertSessionHasNoErrors();
    expect(inPlatform(fn () => $provider->refresh()->credentials['api_key']))->toBe(TEST_SMS_API_KEY);

    // The configuration object refuses to be serialised (for a queue payload or a cache) and hides secrets when dumped.
    $config = SmsProviderConfig::fromModel($provider);
    expect(print_r($config, true))->not->toContain(TEST_SMS_API_KEY)
        ->and(fn () => serialize($config))->toThrow(LogicException::class);

    Log::shouldNotHaveReceived('info', [Mockery::on(fn ($m) => str_contains((string) $m, TEST_SMS_API_KEY))]);
});

it('keeps provider configuration platform-only: schools and billing administrators cannot change it', function () {
    $provider = smsProvider();
    $proprietor = schoolManager($this->fixture['bright'], SchoolRole::Proprietor);
    $billing = makePlatformUser(PlatformRole::BillingAdministrator);

    // School members (even the proprietor) have no route to the platform pages or the credentials.
    $this->actingAs($proprietor)->get($this->platform.'/sms/providers')->assertForbidden();
    $this->actingAs($proprietor)->get('http://brightfuture.platform.test/platform/sms/providers')->assertNotFound();
    // Billing administrators may look (platform.sms.view) but not change anything (platform.sms.manage).
    $this->actingAs($billing)->get($this->platform.'/sms/providers')->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('can.manage', false));
    $this->actingAs($billing)->post($this->platform.'/sms/providers/'.$provider->public_id.'/status', ['active' => '0'])->assertForbidden();
    $this->actingAs($billing)->put($this->platform.'/sms/settings', ['credits_per_segment' => 5])->assertForbidden();
    $this->actingAs($billing)->get($this->platform.'/sms/providers/create')->assertForbidden();

    expect(inPlatform(fn () => $provider->refresh()->is_active))->toBeTrue();
});

it('switches a provider on only with complete credentials and keeps a single default', function () {
    $first = smsProvider(['name' => 'First']);
    $second = inPlatform(fn () => app(SmsProviderService::class)->create(smsAdmin(), [
        'driver' => 'fake', 'name' => 'Second', 'timeout_seconds' => 10, 'max_attempts' => 3, 'retry_backoff_seconds' => 60, 'delivery_reports_enabled' => false,
    ]));

    $this->actingAs(smsAdmin())->post($this->platform.'/sms/providers/'.$second->public_id.'/status', ['active' => '1'])
        ->assertSessionHasErrors('provider');
    $this->actingAs(smsAdmin())->post($this->platform.'/sms/providers/'.$second->public_id.'/default')->assertSessionHasErrors('provider');

    $this->actingAs(smsAdmin())->patch($this->platform.'/sms/providers/'.$second->public_id, [
        'name' => 'Second', 'timeout_seconds' => 10, 'max_attempts' => 3, 'retry_backoff_seconds' => 60, 'delivery_reports_enabled' => false,
        'credentials' => ['api_key' => 'another-test-key-0002'],
    ])->assertSessionHasNoErrors();
    $this->actingAs(smsAdmin())->post($this->platform.'/sms/providers/'.$second->public_id.'/status', ['active' => '1'])->assertSessionHasNoErrors();
    $this->actingAs(smsAdmin())->post($this->platform.'/sms/providers/'.$second->public_id.'/default')->assertSessionHasNoErrors();

    expect(inPlatform(fn () => SmsProvider::query()->where('is_default', true)->pluck('name')->all()))->toBe(['Second'])
        ->and(inPlatform(fn () => app(SmsProviderManager::class)->current()?->name))->toBe('Second')
        ->and(inPlatform(fn () => PlatformAuditLog::query()->whereIn('action', ['platform.sms.provider_activated', 'platform.sms.provider_default'])->count()))->toBe(4)
        ->and($first->public_id)->not->toBe($second->public_id);
});

it('makes SMS unavailable without a usable provider, and never offers the test adapter in production', function () {
    $bright = $this->fixture['bright'];
    seedPlans();
    pricePlan('starter', '300.00');
    activeSubscription($bright);

    expect(inSchool($bright, fn () => app(SmsDispatcher::class)->unavailableReason()))->toContain('no SMS provider');

    smsProvider();
    expect(inSchool($bright, fn () => app(SmsDispatcher::class)->unavailableReason()))->toBeNull();

    app()->detectEnvironment(fn () => 'production');
    expect(app(SmsProviderManager::class)->drivers())->not->toHaveKey('fake')
        ->and(inPlatform(fn () => app(SmsProviderManager::class)->current()))->toBeNull()
        ->and(inSchool($bright, fn () => app(SmsDispatcher::class)->unavailableReason()))->toContain('no SMS provider');
    app()->detectEnvironment(fn () => 'testing');
});

it('implements the provider contract with normalised responses (fake adapter)', function () {
    $provider = smsProvider();
    $adapter = inPlatform(fn () => app(SmsProviderManager::class)->adapter($provider));

    expect($adapter)->toBeInstanceOf(FakeSmsProvider::class)
        ->and(FakeSmsProvider::credentialFields())->toHaveKey('api_key')
        ->and($adapter->segmentLimits())->toBe(['gsm7' => [160, 153], 'ucs2' => [70, 67]]);

    $accepted = $adapter->send(new SmsPayload('+233241000001', 'Hello', 'SCHOOL', 'ref-1'));
    expect($accepted->accepted)->toBeTrue()->and($accepted->providerMessageId)->toStartWith('FAKE-');

    rejectNext('Number barred');
    $refused = $adapter->send(new SmsPayload('+233241000001', 'Hello', 'SCHOOL', 'ref-2'));
    expect($refused->accepted)->toBeFalse()->and($refused->retryable)->toBeFalse()->and($refused->error)->toBe('Number barred');

    // Statuses are mapped to the application's delivery statuses.
    $body = smsReport([
        ['id' => 'e1', 'message_id' => 'A', 'status' => 'delivered'],
        ['id' => 'e2', 'message_id' => 'B', 'status' => 'failed'],
        ['id' => 'e3', 'message_id' => 'C', 'status' => 'accepted'],
        ['id' => 'e4', 'message_id' => 'D', 'status' => 'something-new'],
    ]);
    $request = Request::create('/webhooks/sms/x', 'POST', [], [], [], ['HTTP_X_FAKE_SIGNATURE' => smsSignature($body)], $body);
    expect($adapter->verifyWebhook($request))->toBeTrue()
        ->and(array_map(fn ($r) => $r->status->value, $adapter->parseWebhook($request)))->toBe(['delivered', 'undelivered', 'pending', 'unknown']);

    $forged = Request::create('/webhooks/sms/x', 'POST', [], [], [], ['HTTP_X_FAKE_SIGNATURE' => smsSignature($body, 'wrong-secret')], $body);
    expect($adapter->verifyWebhook($forged))->toBeFalse();

    // Without an API key the adapter refuses instead of pretending to send.
    inPlatform(fn () => $provider->forceFill(['credentials' => []])->save());
    $bare = new FakeSmsProvider(SmsProviderConfig::fromModel($provider->refresh()));
    expect($bare->send(new SmsPayload('+233241000001', 'Hello', null, 'ref-3'))->accepted)->toBeFalse();
});

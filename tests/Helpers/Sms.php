<?php

use App\Enums\Communication\MessageCategory;
use App\Enums\PlatformRole;
use App\Enums\Sms\SmsRecipientType;
use App\Enums\Subscriptions\SmsTransactionType;
use App\Models\Platform\School;
use App\Models\Sms\SmsMessage;
use App\Models\Sms\SmsProvider;
use App\Models\User;
use App\Services\Sms\Data\SmsDraft;
use App\Services\Sms\Data\SmsSubmission;
use App\Services\Sms\Providers\FakeSmsOutbox;
use App\Services\Sms\SmsDispatcher;
use App\Services\Sms\SmsProviderService;
use App\Services\Sms\SmsSettings;
use App\Services\Subscriptions\SmsWalletService;

/*
 * SMS fixtures (Phase 13). Only the fake adapter exists here: it sends nothing, keeps what it was given in the
 * FakeSmsOutbox and answers as told. No real provider, credential or network is involved in any test.
 */

const TEST_SMS_API_KEY = 'test-sms-api-key-not-real-0001';
const TEST_SMS_WEBHOOK_SECRET = 'test-sms-webhook-secret-not-real-0001';
const SMS_WEBHOOK_HOST = 'http://admin.platform.test/webhooks/sms/';

/** A SaaS Administrator (holds platform.sms.manage). */
function smsAdmin(): User
{
    if (! app()->bound('tests.sms_admin')) {
        app()->instance('tests.sms_admin', makePlatformUser(PlatformRole::SaasAdministrator));
    }

    return app('tests.sms_admin');
}

/** The fake provider, complete, switched on and set as default (as an operator would do through the platform pages). */
function smsProvider(array $overrides = []): SmsProvider
{
    return inPlatform(function () use ($overrides) {
        $service = app(SmsProviderService::class);
        $provider = $service->create(smsAdmin(), $overrides + [
            'driver' => 'fake', 'name' => 'Test SMS', 'sender_id' => 'SCHOOL', 'timeout_seconds' => 10, 'max_attempts' => 3,
            'retry_backoff_seconds' => 60, 'delivery_reports_enabled' => true,
            'credentials' => ['api_key' => TEST_SMS_API_KEY], 'webhook_secret' => TEST_SMS_WEBHOOK_SECRET,
        ]);
        $service->setActive(smsAdmin(), $provider, true);
        $service->makeDefault(smsAdmin(), $provider);

        return $provider->refresh();
    });
}

function smsOutbox(): FakeSmsOutbox
{
    return app(FakeSmsOutbox::class);
}

/** Purchased credits for a school (as a verified top-up would add them). */
function smsCredits(School $school, int $credits, ?string $reference = null): void
{
    $reference ??= 'test-topup:'.$school->id.':'.str()->random(8);

    inPlatform(fn () => app(SmsWalletService::class)->credit($school, SmsTransactionType::TopUp, $credits, ['reference' => $reference, 'description' => 'Test credits']));
}

/** Included (allowance-like) credits, through an audited platform adjustment into the included bucket. */
function smsIncluded(School $school, int $credits): void
{
    inPlatform(fn () => app(SmsWalletService::class)->adjust(smsAdmin(), $school, $credits, true, 'Test allowance'));
}

/** @return array<string, int> */
function smsWallet(School $school): array
{
    return inPlatform(fn () => app(SmsWalletService::class)->breakdown($school));
}

function smsPolicy(array $values): void
{
    inPlatform(fn () => app(SmsSettings::class)->update(smsAdmin(), array_merge(app(SmsSettings::class)->all(), $values)));
}

/** Switches SMS on in the school's own notification settings (parents, announcements and attendance alerts included). */
function schoolSmsOn(School $school, User $actor): void
{
    academicSettings($school, $actor, 'notifications', [
        'sms_enabled' => true, 'parent_channels' => ['in_app', 'email', 'sms'], 'announcement_channels' => ['in_app', 'sms'],
    ]);
}

/** Queues one text the way the application does (SmsDispatcher), in the school. */
function queueSms(School $school, string $phone, string $body = 'School closes at noon today.', ?string $dedupe = null): ?SmsMessage
{
    return inSchool($school, fn () => app(SmsDispatcher::class)->queue(new SmsDraft(
        phone: $phone, recipientType: SmsRecipientType::Guardian, recipientId: null, recipientName: 'Test Parent',
        category: MessageCategory::Announcements, event: 'test.sms', body: $body, dedupeKey: $dedupe,
    )));
}

function smsMessages(School $school)
{
    return inSchool($school, fn () => SmsMessage::query()->orderBy('id')->get());
}

/** A delivery report body for the fake adapter, and its signature. */
function smsReport(array $events): string
{
    return json_encode(['events' => $events]);
}

function smsSignature(string $body, string $secret = TEST_SMS_WEBHOOK_SECRET): string
{
    return hash_hmac('sha256', $body, $secret);
}

function postSmsReport($test, SmsProvider $provider, string $body, ?string $signature = null)
{
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

    if ($signature !== null) {
        $server['HTTP_X_FAKE_SIGNATURE'] = $signature;
    }

    return $test->call('POST', SMS_WEBHOOK_HOST.$provider->public_id, [], [], [], $server, $body);
}

function rejectNext(string $reason = 'Number barred'): void
{
    smsOutbox()->next(fn () => SmsSubmission::rejected($reason));
}

function unreachable(): void
{
    smsOutbox()->always(fn () => SmsSubmission::failed('Connection timed out'));
}

/** What the bulk SMS form sends: a category, a title, the text, audiences and classes. Nothing else is read. */
function bulkInput(array $overrides = []): array
{
    return $overrides + [
        'category' => 'announcements', 'title' => 'Early closing', 'body' => 'School closes at noon on Friday.',
        'audiences' => ['parents'], 'targets' => [],
    ];
}

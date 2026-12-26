<?php

use App\Enums\Communication\DeliveryStatus;
use App\Enums\Communication\MessageCategory;
use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Enums\Sms\SmsMessageStatus;
use App\Models\Communication\NotificationDelivery;
use App\Models\Sms\SmsBatch;
use App\Models\User;
use App\Services\Communication\OutgoingMessage;
use App\Services\Communication\SchoolNotifier;
use App\Services\Sms\SmsProviderService;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Phase 13: SMS in the school's notifications, page access, provider secrets and accounts that belong to more than one
| school. Only the fake adapter is used: no real SMS is sent.
*/

beforeEach(function () {
    $this->f = portalSchools();
    $this->bright = $this->f['bright'];
    $this->royal = $this->f['royal'];
    $this->owner = $this->f['owner'];
    $this->provider = smsProvider();
    schoolSmsOn($this->bright, $this->owner);
    smsCredits($this->bright, 10);
});

function feeReminder($school, User $parent, string $key = 'fees-1'): array
{
    return inSchool($school, fn () => app(SchoolNotifier::class)->send(
        new OutgoingMessage(MessageCategory::Fees, 'fees.reminder', dedupeKey: $key, audience: 'parent'),
        [$parent],
        fn () => ['subject' => 'Fees due', 'body' => 'Term 2 fees are due on Friday.'],
    ));
}

it('sends school notifications by SMS through the wallet, once, recorded as accepted rather than delivered', function () {
    $counts = feeReminder($this->bright, $this->f['parentA']);
    $again = feeReminder($this->bright, $this->f['parentA']);

    $message = smsMessages($this->bright)->sole();
    $delivery = inSchool($this->bright, fn () => NotificationDelivery::query()->where('channel', 'sms')->sole());

    expect($counts['sms'])->toBe(1)
        ->and($again['sms'])->toBe(0)
        ->and($message->status)->toBe(SmsMessageStatus::Submitted)
        ->and($message->category)->toBe(MessageCategory::Fees)
        ->and($message->phone)->toBe('+233241000001')
        ->and($message->notification_delivery_id)->toBe($delivery->id)
        ->and($delivery->status)->toBe(DeliveryStatus::Sent)
        ->and(smsWallet($this->bright)['balance'])->toBe(9);

    // Without a usable provider the text is not written at all and is counted as unavailable.
    inPlatform(fn () => app(SmsProviderService::class)->setActive(smsAdmin(), $this->provider, false));
    $off = feeReminder($this->bright, $this->f['parentB'], 'fees-2');
    expect($off['sms'])->toBe(0)->and($off['sms_unavailable'])->toBe(1)->and(smsMessages($this->bright))->toHaveCount(1);
});

it('never shows provider credentials, webhook secrets or their encrypted form on any page', function () {
    $raw = DB::table('sms_providers')->where('id', $this->provider->id)->first(['credentials', 'webhook_secret']);
    $secrets = [TEST_SMS_API_KEY, TEST_SMS_WEBHOOK_SECRET, $raw->credentials, $raw->webhook_secret];
    $admin = schoolManager($this->bright, SchoolRole::SchoolAdministrator);

    $pages = [
        [$this->owner, BRIGHT_SCHOOL.'/sms'], [$this->owner, BRIGHT_SCHOOL.'/sms/messages'], [$admin, BRIGHT_SCHOOL.'/sms/bulk/create'],
        [smsAdmin(), 'http://admin.platform.test/platform/sms'], [smsAdmin(), 'http://admin.platform.test/platform/sms/providers'],
        [smsAdmin(), 'http://admin.platform.test/platform/sms/providers/'.$this->provider->public_id],
        [smsAdmin(), 'http://admin.platform.test/platform/sms/schools/'.$this->bright->public_id],
    ];

    foreach ($pages as [$user, $url]) {
        $content = $this->actingAs($user)->get($url)->assertOk()->getContent();

        foreach ($secrets as $secret) {
            expect($content)->not->toContain($secret);
        }
    }

    // A school member cannot reach the provider pages at all.
    $this->actingAs($this->owner)->get('http://admin.platform.test/platform/sms/providers/'.$this->provider->public_id)->assertForbidden();
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/sms/providers')->assertNotFound();
});

it('renders the platform SMS pages for the roles that hold platform.sms.view only', function () {
    $billing = makePlatformUser(PlatformRole::BillingAdministrator);
    $support = makePlatformUser(PlatformRole::SupportAdministrator);
    $pages = ['/sms' => 'platform/sms/index', '/sms/providers' => 'platform/sms/providers/index', '/sms/settings' => 'platform/sms/settings',
        '/sms/reconciliation' => 'platform/sms/reconciliation', '/sms/schools/'.$this->bright->public_id => 'platform/sms/school',
        '/sms/providers/'.$this->provider->public_id => 'platform/sms/providers/show'];

    foreach ($pages as $path => $component) {
        $this->actingAs(smsAdmin())->get('http://admin.platform.test/platform'.$path)->assertOk()->assertInertia(fn (Assert $p) => $p->component($component));
        $this->actingAs($billing)->get('http://admin.platform.test/platform'.$path)->assertOk();
        $this->actingAs($support)->get('http://admin.platform.test/platform'.$path)->assertForbidden();
    }

    // The school page and the dashboard show recorded figures to those who may see them, and no placeholder.
    $this->actingAs(smsAdmin())->get('http://admin.platform.test/platform/schools/'.$this->bright->public_id)->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('usage.sms.available', true)->where('usage.sms.balance', 10)->where('usage.storage.available', true));
    $this->actingAs($support)->get('http://admin.platform.test/platform/schools/'.$this->bright->public_id)->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('usage.sms.available', false)->missing('usage.sms.balance'));
    $this->actingAs(smsAdmin())->get('http://admin.platform.test/platform')->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('sms.provider', true)->where('sms.walletCredits', 10)->missing('pending.sms'));

    $this->actingAs(smsAdmin())->get('http://admin.platform.test/platform/sms/providers/create')->assertOk();
    $this->actingAs($billing)->get('http://admin.platform.test/platform/sms/providers/create')->assertForbidden();
    $this->actingAs($billing)->put('http://admin.platform.test/platform/sms/settings', ['credits_per_segment' => 5])->assertForbidden();
});

it('keeps an account that belongs to two schools inside the school of each address', function () {
    smsCredits($this->royal, 3);
    $both = User::factory()->create();
    joinSchool($both, $this->bright, SchoolRole::SchoolAdministrator);
    joinSchool($both, $this->royal, SchoolRole::SchoolAdministrator);

    $this->actingAs($both)->get(BRIGHT_SCHOOL.'/sms')->assertOk()->assertInertia(fn (Assert $p) => $p->where('wallet.balance', 10));
    $this->actingAs($both)->get(ROYAL_SCHOOL.'/sms')->assertOk()->assertInertia(fn (Assert $p) => $p->where('wallet.balance', 3));

    $preview = $this->actingAs($both)->post(BRIGHT_SCHOOL.'/sms/bulk/create', bulkInput())->assertOk()->viewData('page')['props']['preview'];
    $this->actingAs($both)->post(BRIGHT_SCHOOL.'/sms/bulk', bulkInput() + ['token' => $preview['token']])->assertSessionHasNoErrors();
    // The same token cannot be replayed on the other school's address.
    $this->actingAs($both)->post(ROYAL_SCHOOL.'/sms/bulk', bulkInput() + ['token' => $preview['token']])->assertSessionHasErrors();

    $batch = inSchool($this->bright, fn () => SmsBatch::query()->sole());
    $this->actingAs($both)->get(ROYAL_SCHOOL.'/sms/bulk/'.$batch->public_id)->assertNotFound();
    $this->actingAs($both)->get(ROYAL_SCHOOL.'/sms/messages')->assertOk()->assertInertia(fn (Assert $p) => $p->has('messages.data', 0));
    $this->actingAs($both)->get(BRIGHT_SCHOOL.'/sms/messages')->assertOk()->assertInertia(fn (Assert $p) => $p->has('messages.data', 2));

    expect(smsWallet($this->bright)['balance'])->toBe(8)->and(smsWallet($this->royal)['balance'])->toBe(3)
        ->and(inSchool($this->royal, fn () => SmsBatch::query()->count()))->toBe(0);
});

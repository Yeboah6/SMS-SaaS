<?php

use App\Enums\Communication\MessageCategory;
use App\Enums\SchoolRole;
use App\Enums\Sms\SmsBatchStatus;
use App\Enums\Sms\SmsEncoding;
use App\Enums\Storage\StorageCategory;
use App\Enums\Subscriptions\AddonType;
use App\Models\Sms\SmsBatch;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Models\User;
use App\Services\Storage\SchoolStorageUsage;
use App\Services\Subscriptions\AddonCatalogueService;
use App\Services\Subscriptions\AddonPurchaseService;
use Illuminate\Support\Facades\DB;

/*
| Phase 13: the SMS, storage and add-on lists load their related records in a fixed number of queries (no query per
| row). Each page is counted with a few rows and with more rows; the counts must be equal.
*/

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->bright = $this->fixture['bright'];
    seedPlans();
    pricePlan('starter', '300.00');
    activeSubscription($this->bright);
    $this->provider = smsProvider();
    $this->admin = schoolManager($this->bright, SchoolRole::SchoolAdministrator);
    $this->proprietor = schoolManager($this->bright);
    smsCredits($this->bright, 100);
    $this->pack = inPlatform(function () {
        $catalogue = app(AddonCatalogueService::class);
        $addon = $catalogue->create(subscriptionAdmin(), ['code' => 'sms-10', 'name' => 'SMS 10', 'type' => AddonType::SmsCredits->value, 'unit_quantity' => 10]);
        $catalogue->setPrices(subscriptionAdmin(), $addon, ['one_time' => '2.00']);
        $catalogue->setActive(subscriptionAdmin(), $addon, true);
        SubscriptionPlan::all()->each(fn ($plan) => $plan->addons()->syncWithoutDetaching([$addon->id]));

        return $addon->refresh();
    });
});

function queriesFor($test, User $user, string $url): int
{
    $test->actingAs($user)->get($url)->assertOk();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $test->actingAs($user)->get($url)->assertOk();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

function addRows($test, int $n): void
{
    for ($i = 0; $i < $n; $i++) {
        $row = $test->rows = ($test->rows ?? 0) + 1;
        queueSms($test->bright, '02410000'.str_pad((string) $row, 2, '0', STR_PAD_LEFT), 'Notice '.$i);
        $purchase = inSchool($test->bright, fn () => app(AddonPurchaseService::class)->request($test->proprietor, $test->bright, $test->pack, 1));
        confirmPayment(inPlatform(fn () => SubscriptionBillingAction::query()->findOrFail($purchase->billing_action_id)));
        inSchool($test->bright, fn () => app(SchoolStorageUsage::class)->register($test->bright, 'local', "schools/{$test->bright->id}/documents/file-{$row}.pdf", StorageCategory::StudentDocuments, 1024, null, $test->admin));
        inSchool($test->bright, fn () => (new SmsBatch)->forceFill([
            'school_id' => $test->bright->id, 'category' => MessageCategory::Announcements, 'title' => 'Batch '.$i, 'body' => 'Text',
            'audiences' => ['parents'], 'targets' => [], 'status' => SmsBatchStatus::Completed, 'encoding' => SmsEncoding::Gsm7,
            'segments' => 1, 'created_by' => $test->admin->id, 'confirmed_at' => now(), 'completed_at' => now(),
        ])->save());
    }
}

it('renders the school and platform SMS, storage and add-on lists without a query per row', function () {
    $pages = [
        [$this->admin, BRIGHT_SCHOOL.'/sms'], [$this->admin, BRIGHT_SCHOOL.'/sms/messages'], [$this->admin, BRIGHT_SCHOOL.'/sms/bulk'],
        [$this->proprietor, BRIGHT_SCHOOL.'/addons'], [$this->proprietor, BRIGHT_SCHOOL.'/storage'],
        [smsAdmin(), 'http://admin.platform.test/platform/sms'], [smsAdmin(), 'http://admin.platform.test/platform/sms/reconciliation'],
        [smsAdmin(), 'http://admin.platform.test/platform/sms/schools/'.$this->bright->public_id],
        [subscriptionAdmin(), 'http://admin.platform.test/platform/storage'], [subscriptionAdmin(), 'http://admin.platform.test/platform/addons/purchases'],
    ];

    addRows($this, 2);
    $few = array_map(fn ($p) => queriesFor($this, $p[0], $p[1]), $pages);
    addRows($this, 6);
    $more = array_map(fn ($p) => queriesFor($this, $p[0], $p[1]), $pages);

    expect(array_combine(array_column($pages, 1), $more))->toBe(array_combine(array_column($pages, 1), $few));
});

<?php

use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Enums\Storage\StorageCategory;
use App\Enums\Subscriptions\AddonType;
use App\Exceptions\Tenancy\TenantViolationException;
use App\Models\People\SchoolDocument;
use App\Models\Storage\StoredFile;
use App\Models\Subscriptions\Addon;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Services\Storage\SchoolStorageUsage;
use App\Services\Subscriptions\AddonCatalogueService;
use App\Services\Subscriptions\AddonPurchaseService;
use App\Services\Subscriptions\PlanCatalogueService;
use App\Services\Subscriptions\SubscriptionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Phase 13: storage usage and quotas. Every school upload is recorded (category, size, who) through
| SchoolStorageUsage; the quota is the plan's storage plus paid storage add-ons while the subscription grants access.
| Files stay private and stay where they are; usage goes down only when a file is actually deleted.
*/

const KB600 = 600 * 1024;

beforeEach(function () {
    $this->fixture = peopleSchools();
    $this->bright = $this->fixture['bright'];
    $this->royal = $this->fixture['royal'];
    $this->manager = schoolManager($this->bright);
    $this->student = makeApplicant($this->bright, $this->manager);
    $this->url = BRIGHT_SCHOOL."/students/{$this->student->public_id}";
    $this->disk = Storage::fake(config('tenancy.storage.disk'));
    Storage::fake(config('tenancy.storage.logo_disk'));
});

function planStorage(?int $mb): void
{
    inPlatform(fn () => app(PlanCatalogueService::class)->update(subscriptionAdmin(), planByCode('starter'), ['storage_quota_mb' => $mb]));
}

function uploadDocument($test, string $title = 'Report', int $kb = 600)
{
    return $test->actingAs($test->manager)->post("{$test->url}/documents", [
        'type' => 'other', 'title' => $title, 'file' => UploadedFile::fake()->create(strtolower($title).'.pdf', $kb, 'application/pdf'),
    ]);
}

function storageOf($school): array
{
    return inSchool($school, fn () => app(SchoolStorageUsage::class)->summary($school));
}

function storageAddon(int $mb): Addon
{
    return inPlatform(function () use ($mb) {
        $catalogue = app(AddonCatalogueService::class);
        $addon = $catalogue->create(subscriptionAdmin(), ['code' => "storage-{$mb}mb", 'name' => "Storage {$mb} MB", 'type' => AddonType::Storage->value, 'unit_quantity' => $mb]);
        $catalogue->setPrices(subscriptionAdmin(), $addon, ['monthly' => '10.00']);
        $catalogue->setActive(subscriptionAdmin(), $addon, true);
        SubscriptionPlan::all()->each(fn ($plan) => $plan->addons()->syncWithoutDetaching([$addon->id]));

        return $addon->refresh();
    });
}

it('records each upload once with its category, size and uploader, and shows usage without paths or names', function () {
    uploadDocument($this, 'Report')->assertSessionHasNoErrors();
    $document = inSchool($this->bright, fn () => SchoolDocument::query()->sole());
    $file = inSchool($this->bright, fn () => StoredFile::query()->sole());

    expect($file->category)->toBe(StorageCategory::StudentDocuments->value)
        ->and($file->size_bytes)->toBe(KB600)
        ->and($file->uploaded_by)->toBe($this->manager->id)
        ->and($file->path)->toBe($document->path)
        ->and(storageOf($this->bright)['usedBytes'])->toBe(KB600)
        ->and(storageOf($this->bright)['state'])->toBe('unlimited');

    $page = $this->actingAs($this->manager)->get(BRIGHT_SCHOOL.'/storage')->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('school/storage/index')->where('storage.usedBytes', KB600)->has('recent', 1)->where('recent.0.uploadedBy', $this->manager->name));
    expect($page->getContent())->not->toContain($document->path)->not->toContain('report.pdf')->not->toContain('Report');

    // Recording the same file again (a rescan) does not count it twice.
    expect(inSchool($this->bright, fn () => app(SchoolStorageUsage::class)->register($this->bright, config('tenancy.storage.disk'), $document->path, StorageCategory::StudentDocuments, KB600)))->toBeFalse()
        ->and(storageOf($this->bright)['usedBytes'])->toBe(KB600);

    // The private download still works, through its authorised route only.
    $this->actingAs($this->manager)->get("{$this->url}/documents/{$document->public_id}")->assertOk()->assertDownload('report.pdf');

    // Removing a document from the list keeps the file (Phase 9: soft deletion), so its storage stays in use.
    $this->actingAs($this->manager)->delete("{$this->url}/documents/{$document->public_id}", ['reason' => 'Wrong file'])->assertSessionHasNoErrors();
    expect($this->disk->exists($document->path))->toBeTrue()->and(storageOf($this->bright)['usedBytes'])->toBe(KB600);
});

it('counts a replaced photo or logo once and frees the storage of a removed file', function () {
    $this->actingAs($this->manager)->post("{$this->url}/photo", ['photo' => UploadedFile::fake()->image('a.png', 80, 80)->size(40)])->assertSessionHasNoErrors();
    $first = inSchool($this->bright, fn () => $this->student->fresh()->photo_path);
    $this->actingAs($this->manager)->post("{$this->url}/photo", ['photo' => UploadedFile::fake()->image('b.png', 80, 80)->size(30)])->assertSessionHasNoErrors();
    $second = inSchool($this->bright, fn () => $this->student->fresh()->photo_path);

    $photos = inSchool($this->bright, fn () => StoredFile::query()->where('category', StorageCategory::Photos->value)->orderBy('id')->get());
    expect($this->disk->exists($first))->toBeFalse()->and($this->disk->exists($second))->toBeTrue()
        ->and($photos)->toHaveCount(2)
        ->and($photos[0]->deleted_at)->not->toBeNull()
        ->and($photos[1]->deleted_at)->toBeNull()
        ->and(storageOf($this->bright)['usedBytes'])->toBe(30 * 1024);

    $settings = BRIGHT_SCHOOL.'/settings';
    $this->actingAs($this->manager)->post($settings.'/branding/logo', ['logo' => UploadedFile::fake()->image('logo.png', 256, 256)->size(20)])->assertSessionHasNoErrors();
    expect(storageOf($this->bright)['usedBytes'])->toBe(50 * 1024);
    $this->actingAs($this->manager)->delete($settings.'/branding/logo')->assertSessionHasNoErrors();
    expect(storageOf($this->bright)['usedBytes'])->toBe(30 * 1024);
});

it('refuses an upload that does not fit, removes the written file again, and counts storage add-ons only once paid', function () {
    planStorage(1);
    uploadDocument($this, 'First')->assertSessionHasNoErrors();
    // Each upload is checked again under the school lock with the usage recorded before it, so two uploads that each
    // fit alone cannot pass the quota together.
    uploadDocument($this, 'Second')->assertSessionHasErrors('file');

    $directory = dirname(inSchool($this->bright, fn () => SchoolDocument::query()->sole()->path));
    expect($this->disk->files($directory))->toHaveCount(1)
        ->and(inSchool($this->bright, fn () => StoredFile::query()->count()))->toBe(1)
        ->and(inSchool($this->bright, fn () => SchoolDocument::query()->count()))->toBe(1)
        ->and(storageOf($this->bright)['quotaBytes'])->toBe(1024 * 1024)
        ->and(storageOf($this->bright)['state'])->toBe('ok');

    // A storage add-on that is requested but not paid adds nothing.
    $addon = storageAddon(1);
    $purchase = inSchool($this->bright, fn () => app(AddonPurchaseService::class)->request($this->manager, $this->bright, $addon, 1));
    uploadDocument($this, 'Second')->assertSessionHasErrors('file');

    confirmPayment(inPlatform(fn () => SubscriptionBillingAction::query()->forSchool($this->bright)->findOrFail($purchase->billing_action_id)));
    uploadDocument($this, 'Second')->assertSessionHasNoErrors();
    expect(storageOf($this->bright)['quotaBytes'])->toBe(2 * 1024 * 1024)
        ->and(storageOf($this->bright)['addonMb'])->toBe(1)
        ->and(storageOf($this->bright)['usedBytes'])->toBe(2 * KB600);

    // Without access (suspended), only the plan's own storage counts: nothing new fits, but every file stays.
    inPlatform(fn () => app(SubscriptionService::class)->suspend(subscriptionAdmin(), $this->bright, 'Unpaid'));
    expect(storageOf($this->bright)['quotaBytes'])->toBe(1024 * 1024)->and(storageOf($this->bright)['state'])->toBe('full');
    $this->actingAs($this->manager)->get(BRIGHT_SCHOOL.'/storage')->assertOk();
    expect(inSchool($this->bright, fn () => StoredFile::query()->current()->count()))->toBe(2);
});

it('treats a plan without storage as unlimited, also after a storage add-on', function () {
    planStorage(null);
    $addon = storageAddon(1);
    $purchase = inSchool($this->bright, fn () => app(AddonPurchaseService::class)->request($this->manager, $this->bright, $addon, 1));
    confirmPayment(inPlatform(fn () => SubscriptionBillingAction::query()->forSchool($this->bright)->findOrFail($purchase->billing_action_id)));

    uploadDocument($this, 'First')->assertSessionHasNoErrors();
    uploadDocument($this, 'Second')->assertSessionHasNoErrors();
    expect(storageOf($this->bright)['quotaBytes'])->toBeNull()->and(storageOf($this->bright)['state'])->toBe('unlimited')
        // A school without a subscription has no limit either.
        ->and(storageOf($this->royal)['quotaBytes'])->toBeNull();
});

it('records files that were stored before tracking once, without moving them', function () {
    uploadDocument($this, 'Tracked')->assertSessionHasNoErrors();
    $root = "schools/{$this->bright->id}";
    $this->disk->put("{$root}/students/{$this->student->public_id}/documents/old.pdf", str_repeat('a', 2048));
    $this->disk->put("{$root}/documents/finance/receipt.pdf", str_repeat('b', 1024));
    $this->disk->put("schools/{$this->royal->id}/documents/finance/theirs.pdf", str_repeat('c', 512));

    $this->artisan('storage:scan')->assertSuccessful();
    $this->artisan('storage:scan')->assertSuccessful();

    $files = inSchool($this->bright, fn () => StoredFile::query()->orderBy('id')->get());
    expect($files)->toHaveCount(3)
        ->and($files->pluck('category')->sort()->values()->all())->toBe([StorageCategory::Finance->value, StorageCategory::StudentDocuments->value, StorageCategory::StudentDocuments->value])
        ->and(storageOf($this->bright)['usedBytes'])->toBe(KB600 + 2048 + 1024)
        ->and(storageOf($this->royal)['usedBytes'])->toBe(512)
        ->and($this->disk->exists("{$root}/students/{$this->student->public_id}/documents/old.pdf"))->toBeTrue();
});

it('keeps each school\'s storage to itself and to members with storage.view', function () {
    uploadDocument($this, 'Report')->assertSessionHasNoErrors();
    $royalAdmin = schoolManager($this->royal, SchoolRole::SchoolAdministrator);

    $this->actingAs($royalAdmin)->get(ROYAL_SCHOOL.'/storage')->assertOk()->assertInertia(fn (Assert $p) => $p->where('storage.usedBytes', 0)->has('recent', 0));
    $this->actingAs($this->manager)->get(ROYAL_SCHOOL.'/storage')->assertForbidden();
    $this->actingAs(schoolManager($this->bright, SchoolRole::Teacher))->get(BRIGHT_SCHOOL.'/storage')->assertForbidden();
    expect(fn () => inSchool($this->royal, fn () => app(SchoolStorageUsage::class)->summary($this->bright)))->toThrow(TenantViolationException::class);

    // The platform sees every school's usage, without file names or paths.
    $billing = makePlatformUser(PlatformRole::BillingAdministrator);
    $page = $this->actingAs($billing)->get('http://admin.platform.test/platform/storage')->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('platform/storage/index')->where('totals.bytes', KB600));
    expect($page->getContent())->not->toContain('report.pdf')->not->toContain("schools/{$this->bright->id}/");
    $this->actingAs($this->manager)->get('http://admin.platform.test/platform/storage')->assertForbidden();
});

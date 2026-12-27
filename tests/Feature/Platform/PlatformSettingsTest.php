<?php

use App\Enums\PlatformRole;
use App\Models\Audit\PlatformAuditLog;
use App\Models\Platform\School;
use App\Models\Platform\SystemSetting;
use App\Services\Platform\PlatformSettings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->host = 'http://admin.platform.test/platform';
    $this->super = makePlatformUser();
});

it('shows the defaults, with GHS as the default currency', function () {
    $this->actingAs($this->super)->get("{$this->host}/settings")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('platform/settings/index')
        ->where('values.general_default_currency', 'GHS')
        ->where('values.regional_default_country', 'GH')
        ->where('values.regional_supported_currencies', ['GHS'])
        ->where('hosts.schoolSuffix', 'platform.test')
        // The shared platform brand (sidebar logo) must not be replaced by a page prop.
        ->where('platform.name', app(PlatformSettings::class)->get('general.platform_name'))
        ->missing('values.general_logo_path'));
});

it('saves settings and uses them for new schools', function () {
    $this->actingAs($this->super)->put("{$this->host}/settings", settingsPayload([
        'general_platform_name' => 'KEK School Cloud', 'general_default_timezone' => 'Africa/Lagos', 'general_default_currency' => 'NGN',
        'regional_supported_currencies' => ['GHS', 'NGN'], 'regional_default_country' => 'NG',
    ]))->assertRedirect();

    expect(app(PlatformSettings::class)->get('general.platform_name'))->toBe('KEK School Cloud');

    $this->actingAs($this->super)->post("{$this->host}/schools", [
        'name' => 'Lagos Prep', 'code' => 'LGP-1', 'type' => 'private', 'email' => 'a@b.test', 'phone' => null, 'country' => 'NG', 'region' => null, 'district' => null, 'slug' => 'lagosprep',
    ]);
    $school = inPlatform(fn () => School::where('code', 'LGP-1')->firstOrFail());

    expect($school->timezone)->toBe('Africa/Lagos')->and($school->currency)->toBe('NGN');
});

it('shares the platform name with every page', function () {
    $this->actingAs($this->super)->put("{$this->host}/settings", settingsPayload(['general_platform_name' => 'KEK School Cloud']));

    $this->actingAs($this->super)->get($this->host)->assertInertia(fn (Assert $page) => $page->where('platform.name', 'KEK School Cloud'));
});

it('validates settings', function (array $override, string $field) {
    $this->actingAs($this->super)->put("{$this->host}/settings", settingsPayload($override))->assertSessionHasErrors($field);
})->with([
    'empty name' => [['general_platform_name' => ''], 'general_platform_name'],
    'bad email' => [['general_support_email' => 'nope'], 'general_support_email'],
    'bad timezone' => [['general_default_timezone' => 'Mars/Olympus'], 'general_default_timezone'],
    'bad currency' => [['general_default_currency' => 'ghs'], 'general_default_currency'],
    'bad country' => [['regional_default_country' => 'Ghana'], 'regional_default_country'],
    'bad locale' => [['regional_default_locale' => 'english'], 'regional_default_locale'],
    'no currencies' => [['regional_supported_currencies' => []], 'regional_supported_currencies'],
    'default not supported' => [['general_default_currency' => 'USD'], 'regional_supported_currencies'],
]);

it('only stores keys that are defined and keeps secrets out of settings', function () {
    $this->actingAs($this->super)->put("{$this->host}/settings", settingsPayload(['paystack_secret_key' => 'sk_live_123', 'general_logo_path' => 'evil.php']));

    $keys = SystemSetting::pluck('setting_key')->all();
    $definitions = array_keys(app(PlatformSettings::class)->definitions());

    expect(array_diff($keys, $definitions))->toBe([])
        ->and(SystemSetting::where('setting_value', 'like', '%sk_live%')->exists())->toBeFalse()
        ->and(SystemSetting::where('setting_key', 'general.logo_path')->exists())->toBeFalse()
        ->and(collect($definitions)->filter(fn ($k) => preg_match('/secret|password|token|api_key|credential/i', $k)))->toBeEmpty();
});

it('audits which settings changed but not their values', function () {
    $this->actingAs($this->super)->put("{$this->host}/settings", settingsPayload(['general_support_email' => 'private.person@kek.test']));

    $log = inPlatform(fn () => PlatformAuditLog::where('action', 'platform.settings.updated')->firstOrFail());

    expect($log->metadata['keys'])->toContain('general.support_email')->and(json_encode($log->metadata))->not->toContain('private.person');
});

it('uploads and removes the platform logo with validation', function () {
    Storage::fake('public');

    $this->actingAs($this->super)->post("{$this->host}/settings/logo", ['logo' => UploadedFile::fake()->image('logo.png', 200, 200)])->assertRedirect();
    $path = app(PlatformSettings::class)->get('general.logo_path');

    expect($path)->toStartWith('platform/logo-');
    Storage::disk('public')->assertExists($path);

    $this->actingAs($this->super)->post("{$this->host}/settings/logo", ['logo' => UploadedFile::fake()->create('virus.php', 10, 'text/php')])->assertSessionHasErrors('logo');
    $this->actingAs($this->super)->post("{$this->host}/settings/logo", ['logo' => UploadedFile::fake()->create('big.png', 5000, 'image/png')])->assertSessionHasErrors('logo');

    $this->actingAs($this->super)->delete("{$this->host}/settings/logo")->assertRedirect();
    Storage::disk('public')->assertMissing($path);
    expect(app(PlatformSettings::class)->get('general.logo_path'))->toBeNull();
});

it('only lets administrators with settings access change settings', function () {
    $this->actingAs(makePlatformUser(PlatformRole::SupportAdministrator))->put("{$this->host}/settings", settingsPayload())->assertForbidden();
    $this->actingAs(makePlatformUser(PlatformRole::BillingAdministrator))->post("{$this->host}/settings/logo", [])->assertForbidden();
    $this->actingAs(makePlatformUser(PlatformRole::SaasAdministrator))->put("{$this->host}/settings", settingsPayload())->assertRedirect();
});

it('rejects unknown setting keys at the service level', function () {
    app(PlatformSettings::class)->get('paystack.secret_key');
})->throws(InvalidArgumentException::class);

<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\UpdatePlatformSettingsRequest;
use App\Services\Platform\PlatformSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SettingsController extends Controller
{
    public function __construct(private readonly PlatformSettings $settings) {}

    public function show(): Response
    {
        $values = $this->settings->all();

        return Inertia::render('platform/settings/index', [
            'values' => collect($values)->mapWithKeys(fn ($v, $k) => [str_replace('.', '_', $k) => $v])->except('general_logo_path')->all(),
            'logoUrl' => $this->settings->logoUrl(),
            // Not named "platform": that is the shared prop with the platform's name and logo (HandleInertiaRequests),
            // and a page prop of the same name would replace it for the layout.
            'hosts' => [
                'domain' => config('tenancy.platform_domain'),
                'adminHost' => config('tenancy.admin_host'),
                'schoolSuffix' => config('tenancy.school_domain_suffix'),
                'reserved' => config('tenancy.reserved_subdomains'),
            ],
            'timezones' => timezone_identifiers_list(),
        ]);
    }

    public function update(UpdatePlatformSettingsRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $values = [];

        foreach (array_keys($this->settings->definitions()) as $key) {
            $field = str_replace('.', '_', $key);

            if (array_key_exists($field, $validated)) {
                $values[$key] = $validated[$field];
            }
        }

        $currency = $values['general.default_currency'] ?? $this->settings->get('general.default_currency');

        if (isset($values['regional.supported_currencies']) && ! in_array($currency, $values['regional.supported_currencies'], true)) {
            throw ValidationException::withMessages(['regional_supported_currencies' => 'The default currency must be in the supported currencies.']);
        }

        $this->settings->update($request->user(), $values);

        return back()->with('success', 'Settings saved');
    }

    public function uploadLogo(Request $request): RedirectResponse
    {
        $request->validate(['logo' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048']]);
        $this->settings->storeLogo($request->user(), $request->file('logo'));

        return back()->with('success', 'Logo updated');
    }

    public function removeLogo(Request $request): RedirectResponse
    {
        $this->settings->removeLogo($request->user());

        return back()->with('success', 'Logo removed');
    }
}

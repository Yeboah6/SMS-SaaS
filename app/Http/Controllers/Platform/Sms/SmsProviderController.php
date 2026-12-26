<?php

namespace App\Http\Controllers\Platform\Sms;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Sms\SmsProvider;
use App\Services\Sms\SmsProviderManager;
use App\Services\Sms\SmsProviderService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Phase 13. SMS provider configuration. Viewing needs platform.sms.view, every change platform.sms.manage (route and
 * service). Credentials and the webhook secret go in, encrypted, and never come back out: the pages get masked values.
 * Only adapters that exist in this installation can be chosen; the test adapter sends nothing and is unavailable in
 * production.
 */
class SmsProviderController extends Controller
{
    public function __construct(private readonly SmsProviderService $providers, private readonly SmsProviderManager $manager) {}

    public function index(Request $request): Response
    {
        return Inertia::render('platform/sms/providers/index', [
            'providers' => SmsProvider::query()->orderByDesc('is_default')->orderBy('name')->get()->map(fn (SmsProvider $p) => $this->providers->present($p))->all(),
            'drivers' => $this->drivers(),
            'can' => ['manage' => $request->user()->can(Permission::PlatformSmsManage->value)],
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('platform/sms/providers/create', ['drivers' => $this->drivers()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'driver' => ['required', 'string', Rule::in(array_keys($this->manager->drivers()))],
            ...$this->rules(),
            'name' => ['required', 'string', 'max:100', Rule::unique('sms_providers', 'name')],
        ]);
        $provider = $this->providers->create($request->user(), $data);

        return redirect("/platform/sms/providers/{$provider->public_id}")->with('success', 'Provider saved (switched off until you switch it on).');
    }

    public function show(Request $request, SmsProvider $provider): Response
    {
        return Inertia::render('platform/sms/providers/show', [
            'provider' => $this->providers->present($provider),
            'can' => ['manage' => $request->user()->can(Permission::PlatformSmsManage->value)],
        ]);
    }

    public function update(Request $request, SmsProvider $provider): RedirectResponse
    {
        $data = $request->validate([
            ...$this->rules(),
            'name' => ['required', 'string', 'max:100', Rule::unique('sms_providers', 'name')->ignore($provider->getKey())],
        ]);
        $this->providers->update($request->user(), $provider, $data);

        return back()->with('success', 'Provider updated.');
    }

    public function status(Request $request, SmsProvider $provider): RedirectResponse
    {
        $active = (bool) $request->validate(['active' => ['required', 'boolean']])['active'];
        $this->providers->setActive($request->user(), $provider, $active);

        return back()->with('success', $active ? 'Provider switched on.' : 'Provider switched off.');
    }

    public function makeDefault(Request $request, SmsProvider $provider): RedirectResponse
    {
        $this->providers->makeDefault($request->user(), $provider);

        return back()->with('success', "{$provider->name} now sends the platform's SMS.");
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function rules(): array
    {
        return [
            // Alphanumeric sender IDs are at most 11 characters; numeric ones (a long code) at most 15 digits.
            'sender_id' => ['nullable', 'string', 'max:15', 'regex:/^(?:[A-Za-z0-9 ]{1,11}|\+?[0-9]{3,15})$/'],
            'endpoint' => ['nullable', 'url:https', 'max:255'],
            'timeout_seconds' => ['required', 'integer', 'min:1', 'max:60'],
            'max_attempts' => ['required', 'integer', 'min:1', 'max:10'],
            'retry_backoff_seconds' => ['required', 'integer', 'min:0', 'max:3600'],
            'delivery_reports_enabled' => ['required', 'boolean'],
            'credentials' => ['nullable', 'array'],
            'credentials.*' => ['nullable', 'string', 'max:500'],
            'webhook_secret' => ['nullable', 'string', 'min:16', 'max:255'],
        ];
    }

    /**
     * @return array<int, array{value: string, label: string, test: bool, fields: array<int, array{key: string, label: string}>}>
     */
    private function drivers(): array
    {
        return array_values(array_map(fn (string $driver, string $class) => [
            'value' => $driver,
            'label' => $class::label(),
            'test' => $this->manager->isTestDriver($driver),
            'fields' => array_map(fn (string $key, string $label) => ['key' => $key, 'label' => $label], array_keys($class::credentialFields()), $class::credentialFields()),
        ], array_keys($this->manager->drivers()), $this->manager->drivers()));
    }
}

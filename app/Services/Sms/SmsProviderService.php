<?php

namespace App\Services\Sms;

use App\Enums\Permission;
use App\Models\Sms\SmsProvider;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Phase 13. Platform management of SMS providers (platform.sms.manage). Credentials and the webhook secret are
 * written encrypted and never read back to the browser: the screens get masked values only. A blank credential field
 * keeps the stored value. The audit log names the fields that changed, never their values.
 */
class SmsProviderService
{
    public function __construct(private readonly SmsProviderManager $manager, private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data): SmsProvider
    {
        $this->authorize($actor);
        $driver = (string) ($data['driver'] ?? '');

        if (! isset($this->manager->drivers()[$driver])) {
            throw ValidationException::withMessages(['driver' => 'Choose an available provider adapter.']);
        }

        $provider = (new SmsProvider)->forceFill(['driver' => $driver, 'is_active' => false, 'is_default' => false, 'created_by' => $actor->getKey()]);
        $changed = $this->fill($provider, $data);
        $provider->save();

        $this->audit->record('platform.sms.provider_created', $provider, ['name' => $provider->name, 'driver' => $driver, 'fields' => $changed], null, $actor);

        return $provider;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, SmsProvider $provider, array $data): SmsProvider
    {
        $this->authorize($actor);
        $changed = $this->fill($provider, $data);
        $provider->forceFill(['updated_by' => $actor->getKey()])->save();

        if ($changed !== []) {
            $this->audit->record('platform.sms.provider_updated', $provider, ['name' => $provider->name, 'fields' => $changed], null, $actor);
        }

        return $provider;
    }

    /** Switches a provider on or off. The default provider must stay usable or be replaced first. */
    public function setActive(User $actor, SmsProvider $provider, bool $active): void
    {
        $this->authorize($actor);

        if ($active && $this->missingCredentials($provider) !== []) {
            throw ValidationException::withMessages(['provider' => 'Enter every credential before switching the provider on.']);
        }

        $provider->forceFill(['is_active' => $active, 'is_default' => $active ? $provider->is_default : false, 'updated_by' => $actor->getKey()])->save();
        $this->audit->record($active ? 'platform.sms.provider_activated' : 'platform.sms.provider_deactivated', $provider, ['name' => $provider->name], null, $actor);
    }

    /** Makes an active provider the one new messages are sent with. */
    public function makeDefault(User $actor, SmsProvider $provider): void
    {
        $this->authorize($actor);

        if (! $provider->is_active) {
            throw ValidationException::withMessages(['provider' => 'Switch the provider on first.']);
        }

        DB::transaction(function () use ($provider, $actor): void {
            SmsProvider::query()->where('is_default', true)->whereKeyNot($provider->getKey())->update(['is_default' => false]);
            $provider->forceFill(['is_default' => true, 'updated_by' => $actor->getKey()])->save();
        });

        $this->audit->record('platform.sms.provider_default', $provider, ['name' => $provider->name], null, $actor);
    }

    /**
     * What the screens may show: never a credential or secret, only whether each is set and its last characters.
     *
     * @return array<string, mixed>
     */
    public function present(SmsProvider $provider): array
    {
        $class = $this->manager->drivers()[$provider->driver] ?? null;
        $fields = $class ? $class::credentialFields() : [];
        $stored = (array) ($provider->credentials ?? []);

        return [
            'id' => $provider->public_id,
            'name' => $provider->name,
            'driver' => $provider->driver,
            'driverLabel' => $class ? $class::label() : $provider->driver.' (not available here)',
            'testDriver' => $this->manager->isTestDriver($provider->driver),
            'isActive' => $provider->is_active,
            'isDefault' => $provider->is_default,
            'senderId' => $provider->sender_id,
            'endpoint' => $provider->endpoint,
            'timeoutSeconds' => $provider->timeout_seconds,
            'maxAttempts' => $provider->max_attempts,
            'retryBackoffSeconds' => $provider->retry_backoff_seconds,
            'deliveryReports' => $provider->delivery_reports_enabled,
            'supportsDeliveryReports' => $class !== null,
            'webhookUrl' => route('webhooks.sms', $provider->public_id),
            'webhookSecret' => self::mask($provider->webhook_secret),
            'credentials' => array_map(fn (string $key, string $label) => ['key' => $key, 'label' => $label, 'value' => self::mask($stored[$key] ?? null)], array_keys($fields), $fields),
            'missingCredentials' => $this->missingCredentials($provider),
            'updatedAt' => $provider->updated_at?->toIso8601String(),
        ];
    }

    public static function mask(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return strlen($value) >= 12 ? '••••'.substr($value, -4) : '••••';
    }

    /**
     * @return array<int, string>
     */
    public function missingCredentials(SmsProvider $provider): array
    {
        $class = $this->manager->drivers()[$provider->driver] ?? null;
        $stored = (array) ($provider->credentials ?? []);

        return $class ? array_values(array_filter(array_keys($class::credentialFields()), fn (string $k) => ($stored[$k] ?? '') === '')) : ['driver'];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, string> names of the fields that changed
     */
    private function fill(SmsProvider $provider, array $data): array
    {
        $changed = [];
        $plain = ['name' => 'name', 'sender_id' => 'sender_id', 'endpoint' => 'endpoint', 'timeout_seconds' => 'timeout_seconds',
            'max_attempts' => 'max_attempts', 'retry_backoff_seconds' => 'retry_backoff_seconds', 'delivery_reports_enabled' => 'delivery_reports_enabled'];

        foreach ($plain as $input => $column) {
            if (array_key_exists($input, $data) && $provider->getAttribute($column) != $data[$input]) {
                $provider->setAttribute($column, $data[$input] === '' ? null : $data[$input]);
                $changed[] = $column;
            }
        }

        $class = $this->manager->drivers()[$provider->driver] ?? null;
        $credentials = (array) ($provider->credentials ?? []);

        foreach (array_keys($class ? $class::credentialFields() : []) as $key) {
            $value = trim((string) ($data['credentials'][$key] ?? ''));

            if ($value !== '' && ($credentials[$key] ?? null) !== $value) {
                $credentials[$key] = $value;
                $changed[] = 'credentials.'.$key;
            }
        }

        $provider->setAttribute('credentials', $credentials);

        $secret = trim((string) ($data['webhook_secret'] ?? ''));

        if ($secret !== '' && $secret !== $provider->webhook_secret) {
            $provider->setAttribute('webhook_secret', $secret);
            $changed[] = 'webhook_secret';
        }

        return $changed;
    }

    private function authorize(User $actor): void
    {
        if (! $actor->hasPermissionTo(Permission::PlatformSmsManage->value)) {
            throw new AuthorizationException;
        }
    }
}

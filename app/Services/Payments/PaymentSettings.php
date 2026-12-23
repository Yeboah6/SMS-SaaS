<?php

namespace App\Services\Payments;

use App\Models\Platform\SystemSetting;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use InvalidArgumentException;

/**
 * Non-secret payment preferences chosen by billing administrators: the default provider, whether each provider is
 * offered, and whether schools may choose. Stored in system_settings under "payments.*". Credentials are never stored
 * here: they come from the environment only (config/payments.php).
 */
class PaymentSettings
{
    /** @var array<string, string|null>|null */
    private ?array $stored = null;

    public function __construct(private readonly AuditLogger $audit) {}

    public function defaultProvider(): string
    {
        $value = $this->stored()['payments.default_provider'] ?? null;

        return in_array($value, $this->providers(), true) ? $value : (string) config('payments.default_provider');
    }

    public function providerEnabled(string $provider): bool
    {
        $value = $this->stored()["payments.provider.{$provider}.enabled"] ?? null;

        return $value === null ? true : $value === '1';
    }

    public function allowProviderChoice(): bool
    {
        $value = $this->stored()['payments.allow_provider_choice'] ?? null;

        return $value === null ? (bool) config('payments.allow_provider_choice') : $value === '1';
    }

    /**
     * @param  array{default_provider?: string, allow_provider_choice?: bool, enabled?: array<string, bool>}  $values
     */
    public function update(User $actor, array $values): void
    {
        $changes = [];

        if (isset($values['default_provider'])) {
            if (! in_array($values['default_provider'], $this->providers(), true)) {
                throw new InvalidArgumentException('Unknown payment provider.');
            }

            $changes['payments.default_provider'] = $values['default_provider'];
        }

        if (array_key_exists('allow_provider_choice', $values)) {
            $changes['payments.allow_provider_choice'] = $values['allow_provider_choice'] ? '1' : '0';
        }

        foreach ($values['enabled'] ?? [] as $provider => $enabled) {
            if (! in_array($provider, $this->providers(), true)) {
                throw new InvalidArgumentException('Unknown payment provider.');
            }

            $changes["payments.provider.{$provider}.enabled"] = $enabled ? '1' : '0';
        }

        $changed = [];

        foreach ($changes as $key => $value) {
            if (($this->stored()[$key] ?? null) === $value) {
                continue;
            }

            $setting = SystemSetting::query()->where('setting_key', $key)->first() ?? (new SystemSetting)->forceFill(['setting_key' => $key]);
            $setting->forceFill(['setting_value' => $value, 'value_type' => 'string', 'updated_by' => $actor->getKey()])->save();
            $changed[$key] = $value;
        }

        $this->stored = null;

        if ($changed !== []) {
            $this->audit->record('platform.payments.providers_configured', null, ['changes' => $changed], null, $actor);
        }
    }

    /**
     * @return array<int, string>
     */
    public function providers(): array
    {
        return array_keys((array) config('payments.providers'));
    }

    /**
     * @return array<string, string|null>
     */
    private function stored(): array
    {
        return $this->stored ??= SystemSetting::query()->where('setting_key', 'like', 'payments.%')->pluck('setting_value', 'setting_key')->all();
    }
}

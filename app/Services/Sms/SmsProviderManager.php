<?php

namespace App\Services\Sms;

use App\Contracts\Sms\SmsProvider as SmsProviderContract;
use App\Models\Sms\SmsProvider;
use App\Services\Sms\Data\SmsProviderConfig;
use InvalidArgumentException;

/**
 * Phase 13. Finds the provider to send with (the active default provider) and builds its adapter from config/sms.php.
 * Test adapters are refused in production. Nothing outside this class knows which provider is in use.
 */
class SmsProviderManager
{
    /** @var array<int, SmsProviderContract> */
    private array $built = [];

    /**
     * Adapters that may be configured here, driver => class.
     *
     * @return array<string, class-string<SmsProviderContract>>
     */
    public function drivers(): array
    {
        $drivers = (array) config('sms.drivers', []);

        if (app()->environment('production')) {
            $drivers = array_diff_key($drivers, array_flip((array) config('sms.test_drivers', [])));
        }

        return $drivers;
    }

    public function isTestDriver(string $driver): bool
    {
        return in_array($driver, (array) config('sms.test_drivers', []), true);
    }

    /** The provider new messages are sent with, or null when none is active. */
    public function current(): ?SmsProvider
    {
        $provider = SmsProvider::query()->where('is_default', true)->where('is_active', true)->first();

        return $provider !== null && isset($this->drivers()[$provider->driver]) ? $provider : null;
    }

    public function available(): bool
    {
        return $this->current() !== null;
    }

    public function adapter(SmsProvider $provider): SmsProviderContract
    {
        // Keyed by the record's last change too, so changed credentials or settings are never served from an old copy.
        $key = $provider->getKey().':'.$provider->updated_at?->getTimestamp();

        if (isset($this->built[$key])) {
            return $this->built[$key];
        }

        $class = $this->drivers()[$provider->driver] ?? throw new InvalidArgumentException('This SMS provider cannot be used here.');

        return $this->built[$key] = new $class(SmsProviderConfig::fromModel($provider));
    }
}

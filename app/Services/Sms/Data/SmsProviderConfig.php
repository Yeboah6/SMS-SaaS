<?php

namespace App\Services\Sms\Data;

use App\Models\Sms\SmsProvider;

/**
 * Phase 13. What an adapter needs to talk to its provider, read from an sms_providers row. Holds decrypted
 * credentials in memory only; it is never serialised, logged or sent to the browser.
 */
final class SmsProviderConfig
{
    /**
     * @param  array<string, string>  $credentials
     */
    public function __construct(
        public readonly string $driver,
        public readonly ?int $providerId,
        #[\SensitiveParameter] public readonly array $credentials,
        public readonly ?string $senderId,
        public readonly ?string $endpoint,
        public readonly int $timeoutSeconds,
        #[\SensitiveParameter] public readonly ?string $webhookSecret,
        public readonly bool $deliveryReports,
    ) {}

    public static function fromModel(SmsProvider $provider): self
    {
        return new self(
            driver: $provider->driver,
            providerId: $provider->getKey(),
            credentials: array_map('strval', (array) ($provider->credentials ?? [])),
            senderId: $provider->sender_id,
            endpoint: $provider->endpoint,
            timeoutSeconds: max(1, (int) $provider->timeout_seconds),
            webhookSecret: $provider->webhook_secret,
            deliveryReports: (bool) $provider->delivery_reports_enabled,
        );
    }

    public function credential(string $key): ?string
    {
        $value = $this->credentials[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['driver' => $this->driver, 'providerId' => $this->providerId, 'credentials' => '[hidden]', 'webhookSecret' => '[hidden]'];
    }

    public function __serialize(): array
    {
        throw new \LogicException('SMS provider configuration is not serialisable.');
    }
}

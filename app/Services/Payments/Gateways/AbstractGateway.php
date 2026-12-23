<?php

namespace App\Services\Payments\Gateways;

use App\Contracts\Payments\PaymentGateway;
use App\Exceptions\Payments\GatewayException;
use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Shared HTTP handling for provider adapters: authentication, timeouts, safe error classification and logging that
 * never includes credentials or full provider payloads.
 */
abstract class AbstractGateway implements PaymentGateway
{
    /** Methods the application knows how to offer. Providers map them to their own channel names. */
    public const METHODS = ['card', 'mobile_money'];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(protected readonly array $config) {}

    public function label(): string
    {
        return (string) ($this->config['label'] ?? ucfirst($this->name()));
    }

    public function mode(): string
    {
        return ($this->config['mode'] ?? 'test') === 'live' ? 'live' : 'test';
    }

    public function isConfigured(): bool
    {
        return $this->configurationProblems() === [];
    }

    /**
     * @return array<int, string>
     */
    public function configurationProblems(): array
    {
        $problems = [];

        if (! ($this->config['enabled'] ?? false)) {
            $problems[] = 'The provider is disabled.';
        }

        foreach ($this->requiredSettings() as $key => $label) {
            if (blank($this->config[$key] ?? null)) {
                $problems[] = "{$label} is not set.";
            }
        }

        $secret = (string) ($this->config['secret_key'] ?? '');

        if ($secret !== '' && $this->keyMode($secret) !== null && $this->keyMode($secret) !== $this->mode()) {
            $problems[] = "The secret key does not match the configured {$this->mode()} mode.";
        }

        if ($this->mode() === 'live' && ! app()->isProduction()) {
            $problems[] = 'Live credentials are refused outside production. Use test credentials.';
        }

        return $problems;
    }

    /**
     * @return array<int, string>
     */
    public function supportedMethods(string $currency): array
    {
        $configured = (array) ($this->config['channels'][$currency] ?? []);

        return array_values(array_intersect(self::METHODS, array_map('trim', $configured)));
    }

    /**
     * Settings that must be present, keyed by config key, with a label safe to display.
     *
     * @return array<string, string>
     */
    abstract protected function requiredSettings(): array;

    /** test | live inferred from a key prefix, or null when the prefix is not recognised. */
    abstract protected function keyMode(string $secretKey): ?string;

    protected function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) $this->config['base_url'], '/'))
            ->withToken((string) $this->config['secret_key'])
            ->acceptJson()
            ->asJson()
            ->timeout((int) config('payments.timeout', 20))
            ->connectTimeout((int) config('payments.connect_timeout', 10));
    }

    /**
     * Sends a request and classifies transport failures. A 5xx answer is "uncertain" (the provider may have acted);
     * 4xx answers are returned for the caller to interpret.
     *
     * @param  Closure(PendingRequest): Response  $call
     */
    protected function send(string $operation, Closure $call, bool $connectFailureIsUnavailable = true): Response
    {
        if (! $this->isConfigured()) {
            throw GatewayException::notConfigured($this->name());
        }

        try {
            $response = $call($this->http());
        } catch (ConnectionException $e) {
            $unavailable = $connectFailureIsUnavailable && preg_match('/cURL error (6|7)\b|Could not resolve|Failed to connect|Connection refused/i', $e->getMessage());
            Log::warning('payments.gateway_unreachable', ['provider' => $this->name(), 'operation' => $operation, 'unavailable' => (bool) $unavailable]);

            throw $unavailable ? GatewayException::unavailable($this->name()) : GatewayException::uncertain($this->name());
        }

        if ($response->serverError()) {
            Log::warning('payments.gateway_server_error', ['provider' => $this->name(), 'operation' => $operation, 'status' => $response->status()]);

            throw GatewayException::uncertain($this->name(), 'The payment provider reported a temporary error.');
        }

        return $response;
    }

    /** A provider message, shortened and stripped of anything that is not plain text. */
    protected function safeMessage(mixed $message, string $fallback): string
    {
        $text = is_string($message) ? trim(strip_tags($message)) : '';

        return $text === '' ? $fallback : mb_substr($text, 0, 200);
    }

    /** Exact decimal from a JSON number or string (never via float arithmetic). */
    protected function decimal(mixed $value): ?BigDecimal
    {
        if (is_int($value) || (is_string($value) && preg_match('/^-?\d+(\.\d+)?$/', $value))) {
            return BigDecimal::of((string) $value);
        }

        if (is_float($value)) {
            // json_encode gives the shortest exact representation of the decoded number (serialize_precision -1).
            return BigDecimal::of((string) json_encode($value));
        }

        return null;
    }

    /**
     * Scalar metadata only, so nothing structured from the provider is carried around.
     *
     * @return array<string, scalar|null>
     */
    protected function scalarMetadata(mixed $metadata): array
    {
        if (! is_array($metadata)) {
            return [];
        }

        return array_filter($metadata, fn ($value, $key) => is_string($key) && (is_scalar($value) || $value === null), ARRAY_FILTER_USE_BOTH);
    }
}

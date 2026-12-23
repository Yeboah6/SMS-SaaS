<?php

namespace App\Services\Payments;

use App\Contracts\Payments\PaymentGateway;
use App\Services\Payments\Gateways\FlutterwaveGateway;
use App\Services\Payments\Gateways\PaystackGateway;
use InvalidArgumentException;

/** Resolves provider adapters and decides which may be offered at checkout. */
class PaymentGatewayManager
{
    /** @var array<string, PaymentGateway> */
    private array $resolved = [];

    public function __construct(private readonly PaymentSettings $settings) {}

    public function get(string $name): PaymentGateway
    {
        $config = config("payments.providers.{$name}");

        if (! is_array($config)) {
            throw new InvalidArgumentException('Unknown payment provider.');
        }

        return $this->resolved[$name] ??= match ($name) {
            'paystack' => new PaystackGateway($config),
            'flutterwave' => new FlutterwaveGateway($config),
            default => throw new InvalidArgumentException('Unknown payment provider.'),
        };
    }

    /**
     * @return array<string, PaymentGateway>
     */
    public function all(): array
    {
        $gateways = [];

        foreach ($this->settings->providers() as $name) {
            $gateways[$name] = $this->get($name);
        }

        return $gateways;
    }

    /** Configured, switched on by the platform, and able to take this currency. */
    public function isAvailable(string $name, string $currency): bool
    {
        if (! in_array($name, $this->settings->providers(), true)) {
            return false;
        }

        $gateway = $this->get($name);

        return $gateway->isConfigured() && $this->settings->providerEnabled($name) && $gateway->supportedMethods($currency) !== [];
    }

    /**
     * Providers a school may use for this currency, default provider first. Without provider choice only the default
     * (or, if it is unavailable, the first available one) is offered.
     *
     * @return array<string, PaymentGateway>
     */
    public function available(string $currency): array
    {
        $available = array_filter($this->all(), fn (PaymentGateway $g) => $this->isAvailable($g->name(), $currency));
        $default = $this->settings->defaultProvider();

        if (isset($available[$default])) {
            $available = [$default => $available[$default]] + $available;
        }

        return $this->settings->allowProviderChoice() ? $available : array_slice($available, 0, 1, true);
    }

    public function forWebhook(string $name): PaymentGateway
    {
        return $this->get($name);
    }
}

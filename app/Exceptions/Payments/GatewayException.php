<?php

namespace App\Exceptions\Payments;

use RuntimeException;

/**
 * A provider call that did not produce a usable answer. The kind drives what may happen next:
 * - unavailable: the request certainly did not reach the provider (another provider may be offered);
 * - rejected: the provider definitively refused it (a new attempt may be made);
 * - uncertain: the provider may have processed it (verify before anything else);
 * - not_configured: the provider cannot be used.
 * Messages are safe to show and log: they never contain credentials or full provider payloads.
 */
class GatewayException extends RuntimeException
{
    public const UNAVAILABLE = 'unavailable';

    public const REJECTED = 'rejected';

    public const UNCERTAIN = 'uncertain';

    public const NOT_CONFIGURED = 'not_configured';

    public function __construct(public readonly string $kind, string $message, public readonly string $provider = '')
    {
        parent::__construct($message);
    }

    public static function unavailable(string $provider, string $message = 'The payment provider could not be reached.'): self
    {
        return new self(self::UNAVAILABLE, $message, $provider);
    }

    public static function rejected(string $provider, string $message): self
    {
        return new self(self::REJECTED, $message, $provider);
    }

    public static function uncertain(string $provider, string $message = 'The payment provider did not answer in time.'): self
    {
        return new self(self::UNCERTAIN, $message, $provider);
    }

    public static function notConfigured(string $provider): self
    {
        return new self(self::NOT_CONFIGURED, 'This payment provider is not configured.', $provider);
    }
}

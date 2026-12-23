<?php

namespace App\Contracts\Payments;

use App\Services\Payments\Gateways\CheckoutRequest;
use App\Services\Payments\Gateways\CheckoutSession;
use App\Services\Payments\Gateways\GatewayRefund;
use App\Services\Payments\Gateways\GatewayTransaction;
use App\Services\Payments\Gateways\WebhookNotification;
use App\Support\Money;
use Illuminate\Http\Request;

/**
 * A payment provider. Everything provider-specific (endpoints, field names, status words, signatures, amounts in
 * minor units) stays inside the implementation; the rest of the application sees only these methods and value objects.
 *
 * Errors: implementations throw GatewayException with a kind that says whether the request certainly did not reach the
 * provider (unavailable), was definitively refused (rejected), or may have been processed (uncertain).
 */
interface PaymentGateway
{
    /** Machine name: paystack | flutterwave. */
    public function name(): string;

    public function label(): string;

    /** test | live, from configuration. */
    public function mode(): string;

    /** Enabled and holding the credentials it needs for checkout, verification and webhooks. */
    public function isConfigured(): bool;

    /**
     * Human-readable reasons the provider cannot be used (never containing secret values).
     *
     * @return array<int, string>
     */
    public function configurationProblems(): array;

    /**
     * Payment methods (card, mobile_money) enabled on the account for a currency.
     *
     * @return array<int, string>
     */
    public function supportedMethods(string $currency): array;

    /** Creates a provider-hosted checkout. The amount is the server's amount; no card or wallet data passes through. */
    public function initialize(CheckoutRequest $request): CheckoutSession;

    /**
     * Server-side verification of the transaction with our reference (and, where known, the provider transaction id).
     * Returns a not-found result when the provider has no such transaction.
     */
    public function verify(string $reference, ?string $providerTransactionId = null): GatewayTransaction;

    /** Checks the webhook signature on the raw body. Must use constant-time comparison. */
    public function verifyWebhookSignature(Request $request): bool;

    /** Normalises a webhook whose signature has already been verified. Throws InvalidArgumentException when malformed. */
    public function parseWebhook(Request $request): WebhookNotification;

    public function supportsRefunds(): bool;

    public function supportsPartialRefunds(): bool;

    public function refund(string $reference, ?string $providerTransactionId, Money $amount, string $reason): GatewayRefund;

    public function refundStatus(string $providerRefundReference): GatewayRefund;
}

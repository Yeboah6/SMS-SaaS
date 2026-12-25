<?php

namespace App\Services\Payments\Gateways;

use App\Enums\Payments\PaymentStatus;
use App\Enums\Payments\RefundStatus;
use App\Exceptions\Payments\GatewayException;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Paystack (primary provider). Transaction API: POST /transaction/initialize, GET /transaction/verify/:reference,
 * POST /refund, GET /refund/:id. Amounts are sent and received in the currency's smallest unit.
 *
 * Webhooks: the current mechanism is the Paystack-Signature header, "t=<unix>,v1=<key id>:<hex>" (several v1 values
 * during a secret rotation), an HMAC-SHA512 of "<t>.<raw body>" keyed with the webhook signing secret (whsec_...).
 * The legacy X-Paystack-Signature header (HMAC-SHA512 of the raw body keyed with the secret key) is accepted only when
 * PAYSTACK_LEGACY_WEBHOOK_SIGNATURE is enabled for an account without a signing secret.
 */
class PaystackGateway extends AbstractGateway
{
    /** Paystack channel names for the application's methods. */
    private const CHANNELS = ['card' => 'card', 'mobile_money' => 'mobile_money'];

    public function name(): string
    {
        return 'paystack';
    }

    protected function requiredSettings(): array
    {
        $required = ['secret_key' => 'PAYSTACK_SECRET_KEY'];

        if (! ($this->config['legacy_signature'] ?? false)) {
            $required['webhook_secret'] = 'PAYSTACK_WEBHOOK_SECRET';
        }

        return $required;
    }

    protected function keyMode(string $secretKey): ?string
    {
        return match (true) {
            str_starts_with($secretKey, 'sk_test_') => 'test',
            str_starts_with($secretKey, 'sk_live_') => 'live',
            default => null,
        };
    }

    public function initialize(CheckoutRequest $request): CheckoutSession
    {
        $methods = $request->method !== null ? [$request->method] : $this->supportedMethods($request->amount->currency);

        $response = $this->send('initialize', fn ($http) => $http->post('/transaction/initialize', [
            'email' => $request->email,
            'amount' => $request->amount->minor(),
            'currency' => $request->amount->currency,
            'reference' => $request->reference,
            'callback_url' => $request->callbackUrl,
            'channels' => array_values(array_map(fn (string $m) => self::CHANNELS[$m], array_intersect($methods, array_keys(self::CHANNELS)))),
            'metadata' => [...$request->metadata, 'cancel_action' => $request->callbackUrl],
        ] + ($request->subaccount !== null ? ['subaccount' => $request->subaccount] : [])));

        $url = $response->json('data.authorization_url');

        if (! $response->successful() || $response->json('status') !== true || ! is_string($url) || ! str_starts_with($url, 'https://')) {
            throw GatewayException::rejected($this->name(), $this->safeMessage($response->json('message'), 'Paystack refused to start the payment.'));
        }

        return new CheckoutSession($request->reference, $url);
    }

    public function verify(string $reference, ?string $providerTransactionId = null): GatewayTransaction
    {
        $response = $this->send('verify', fn ($http) => $http->get('/transaction/verify/'.rawurlencode($reference)), false);

        if ($response->status() === 404 || ($response->clientError() && str_contains(strtolower((string) $response->json('message')), 'not found'))) {
            return GatewayTransaction::notFound($reference);
        }

        $data = $response->json('data');

        if (! $response->successful() || $response->json('status') !== true || ! is_array($data)) {
            throw GatewayException::uncertain($this->name(), $this->safeMessage($response->json('message'), 'Paystack could not verify the transaction.'));
        }

        $currency = is_string($data['currency'] ?? null) ? strtoupper($data['currency']) : null;
        $minor = $data['amount'] ?? null;

        return new GatewayTransaction(
            found: true,
            reference: (string) ($data['reference'] ?? ''),
            transactionId: isset($data['id']) ? (string) $data['id'] : null,
            status: $this->status((string) ($data['status'] ?? '')),
            amount: $currency !== null && (is_int($minor) || (is_string($minor) && ctype_digit($minor))) ? Money::fromMinor($minor, $currency) : null,
            method: $this->method($data['channel'] ?? null),
            paidAt: ! empty($data['paid_at']) ? CarbonImmutable::parse($data['paid_at']) : null,
            providerStatus: mb_substr((string) ($data['status'] ?? ''), 0, 40),
            message: $this->safeMessage($data['gateway_response'] ?? null, ''),
            metadata: $this->scalarMetadata($data['metadata'] ?? null),
        );
    }

    public function verifyWebhookSignature(Request $request): bool
    {
        $body = $request->getContent();
        $header = (string) $request->header('Paystack-Signature', '');
        $secret = (string) ($this->config['webhook_secret'] ?? '');

        if ($header !== '' && $secret !== '') {
            return $this->verifyCurrentSignature($header, $body, $secret);
        }

        $legacy = (string) $request->header('X-Paystack-Signature', '');
        $key = (string) ($this->config['secret_key'] ?? '');

        if (($this->config['legacy_signature'] ?? false) && $legacy !== '' && $key !== '') {
            return hash_equals(hash_hmac('sha512', $body, $key), strtolower($legacy));
        }

        return false;
    }

    private function verifyCurrentSignature(string $header, string $body, string $secret): bool
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            [$name, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($name === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($name === 'v1' && $value !== '') {
                // "<key id>:<signature>"; the key id identifies which secret signed it during a rotation.
                $signatures[] = str_contains($value, ':') ? substr($value, strrpos($value, ':') + 1) : $value;
            }
        }

        $tolerance = (int) ($this->config['signature_tolerance'] ?? 300);

        if ($timestamp === null || $signatures === [] || abs(time() - $timestamp) > $tolerance) {
            return false;
        }

        $expected = hash_hmac('sha512', $timestamp.'.'.$body, $secret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, strtolower($signature))) {
                return true;
            }
        }

        return false;
    }

    public function parseWebhook(Request $request): WebhookNotification
    {
        $payload = json_decode($request->getContent(), true);

        if (! is_array($payload) || ! is_string($payload['event'] ?? null) || ! is_array($payload['data'] ?? null)) {
            throw new InvalidArgumentException('Malformed Paystack event.');
        }

        $event = mb_substr($payload['event'], 0, 60);
        $data = $payload['data'];
        $kind = match (true) {
            str_starts_with($event, 'charge.') => WebhookNotification::CHARGE,
            str_starts_with($event, 'refund.') => WebhookNotification::REFUND,
            default => WebhookNotification::OTHER,
        };

        $reference = $kind === WebhookNotification::REFUND ? ($data['transaction_reference'] ?? null) : ($data['reference'] ?? null);

        return new WebhookNotification(
            kind: $kind,
            eventType: $event,
            // Paystack sends no event id; retries carry the same signed body, so its hash identifies the delivery.
            dedupeKey: 'sha256:'.hash('sha256', $request->getContent()),
            reference: is_scalar($reference) ? mb_substr((string) $reference, 0, 60) : null,
            transactionId: $kind === WebhookNotification::CHARGE && isset($data['id']) && is_scalar($data['id']) ? (string) $data['id'] : null,
            refundReference: $kind === WebhookNotification::REFUND && isset($data['id']) && is_scalar($data['id']) ? (string) $data['id'] : null,
            summary: array_filter([
                'status' => is_scalar($data['status'] ?? null) ? (string) $data['status'] : null,
                'currency' => is_scalar($data['currency'] ?? null) ? (string) $data['currency'] : null,
                'amount_minor' => is_scalar($data['amount'] ?? null) ? (string) $data['amount'] : null,
                'channel' => is_scalar($data['channel'] ?? null) ? (string) $data['channel'] : null,
            ], fn ($v) => $v !== null),
        );
    }

    public function supportsRefunds(): bool
    {
        return true;
    }

    public function supportsPartialRefunds(): bool
    {
        return true;
    }

    public function refund(string $reference, ?string $providerTransactionId, Money $amount, string $reason): GatewayRefund
    {
        $response = $this->send('refund', fn ($http) => $http->post('/refund', [
            'transaction' => $providerTransactionId ?? $reference,
            'amount' => $amount->minor(),
            'currency' => $amount->currency,
            'merchant_note' => mb_substr($reason, 0, 200),
        ]), false);

        if (! $response->successful() || $response->json('status') !== true) {
            throw GatewayException::rejected($this->name(), $this->safeMessage($response->json('message'), 'Paystack refused the refund.'));
        }

        return new GatewayRefund(
            $this->scalarString($response->json('data.id')),
            $this->refundState((string) $response->json('data.status')),
            $this->safeMessage($response->json('message'), ''),
        );
    }

    public function refundStatus(string $providerRefundReference): GatewayRefund
    {
        $response = $this->send('refund_status', fn ($http) => $http->get('/refund/'.rawurlencode($providerRefundReference)), false);

        if (! $response->successful() || $response->json('status') !== true) {
            throw GatewayException::uncertain($this->name(), $this->safeMessage($response->json('message'), 'Paystack could not report the refund status.'));
        }

        return new GatewayRefund($providerRefundReference, $this->refundState((string) $response->json('data.status')));
    }

    private function status(string $status): PaymentStatus
    {
        return match (strtolower($status)) {
            'success' => PaymentStatus::Successful,
            'failed' => PaymentStatus::Failed,
            'reversed' => PaymentStatus::Reversed,
            // "abandoned": the checkout was opened but not completed; it may still be completed, so it stays pending.
            'abandoned' => PaymentStatus::Pending,
            'ongoing', 'pending', 'processing', 'queued' => PaymentStatus::Processing,
            default => PaymentStatus::Pending,
        };
    }

    private function refundState(string $status): RefundStatus
    {
        return match (strtolower($status)) {
            'processed' => RefundStatus::Processed,
            'failed' => RefundStatus::Failed,
            'pending' => RefundStatus::Pending,
            default => RefundStatus::Processing,
        };
    }

    private function method(mixed $channel): ?string
    {
        return match ($channel) {
            'card' => 'card',
            'mobile_money' => 'mobile_money',
            default => is_string($channel) && $channel !== '' ? mb_substr($channel, 0, 30) : null,
        };
    }

    private function scalarString(mixed $value): ?string
    {
        return is_scalar($value) && $value !== '' ? mb_substr((string) $value, 0, 60) : null;
    }
}

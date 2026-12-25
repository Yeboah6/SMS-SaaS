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
 * Flutterwave (alternative provider), Standard hosted checkout on the v3 API: POST /payments, GET
 * /transactions/:id/verify (or /transactions/verify_by_reference?tx_ref=), POST /transactions/:id/refund, GET /refunds/:id.
 * Amounts are decimal major units. Webhooks carry the dashboard "secret hash" in the verif-hash header; webhook values
 * are never trusted as proof of payment: every transaction is re-verified with the API.
 */
class FlutterwaveGateway extends AbstractGateway
{
    /** Flutterwave payment_options per application method and currency. */
    private const OPTIONS = ['card' => ['*' => 'card'], 'mobile_money' => ['GHS' => 'mobilemoneyghana']];

    public function name(): string
    {
        return 'flutterwave';
    }

    protected function requiredSettings(): array
    {
        return ['secret_key' => 'FLUTTERWAVE_SECRET_KEY', 'secret_hash' => 'FLUTTERWAVE_SECRET_HASH'];
    }

    protected function keyMode(string $secretKey): ?string
    {
        return match (true) {
            str_starts_with($secretKey, 'FLWSECK_TEST') => 'test',
            str_starts_with($secretKey, 'FLWSECK-') => 'live',
            default => null,
        };
    }

    public function supportedMethods(string $currency): array
    {
        return array_values(array_filter(parent::supportedMethods($currency), fn (string $m) => $this->option($m, $currency) !== null));
    }

    public function initialize(CheckoutRequest $request): CheckoutSession
    {
        $currency = $request->amount->currency;
        $methods = $request->method !== null ? [$request->method] : $this->supportedMethods($currency);

        $response = $this->send('initialize', fn ($http) => $http->post('/payments', [
            'tx_ref' => $request->reference,
            'amount' => $request->amount->amount(),
            'currency' => $currency,
            'redirect_url' => $request->callbackUrl,
            'payment_options' => implode(',', array_filter(array_map(fn (string $m) => $this->option($m, $currency), $methods))),
            'customer' => ['email' => $request->email, 'name' => $request->customerName],
            'meta' => $request->metadata,
            'customizations' => ['title' => mb_substr((string) config('payments.issuer.name'), 0, 60), 'description' => mb_substr($request->description, 0, 100)],
        ] + ($request->subaccount !== null ? ['subaccounts' => [['id' => $request->subaccount]]] : [])));

        $url = $response->json('data.link');

        if (! $response->successful() || $response->json('status') !== 'success' || ! is_string($url) || ! str_starts_with($url, 'https://')) {
            throw GatewayException::rejected($this->name(), $this->safeMessage($response->json('message'), 'Flutterwave refused to start the payment.'));
        }

        return new CheckoutSession($request->reference, $url);
    }

    public function verify(string $reference, ?string $providerTransactionId = null): GatewayTransaction
    {
        $response = $providerTransactionId !== null && ctype_digit($providerTransactionId)
            ? $this->send('verify', fn ($http) => $http->get('/transactions/'.$providerTransactionId.'/verify'), false)
            : $this->send('verify', fn ($http) => $http->get('/transactions/verify_by_reference', ['tx_ref' => $reference]), false);

        if ($response->status() === 404 || ($response->clientError() && preg_match('/no transaction/i', (string) $response->json('message')))) {
            return GatewayTransaction::notFound($reference);
        }

        $data = $response->json('data');

        if (! $response->successful() || $response->json('status') !== 'success' || ! is_array($data)) {
            throw GatewayException::uncertain($this->name(), $this->safeMessage($response->json('message'), 'Flutterwave could not verify the transaction.'));
        }

        $currency = is_string($data['currency'] ?? null) ? strtoupper($data['currency']) : null;
        $amount = $this->decimal($data['amount'] ?? null);

        return new GatewayTransaction(
            found: true,
            reference: (string) ($data['tx_ref'] ?? ''),
            transactionId: isset($data['id']) && is_scalar($data['id']) ? (string) $data['id'] : null,
            status: $this->status((string) ($data['status'] ?? '')),
            amount: $currency !== null && $amount !== null ? Money::of($amount, $currency) : null,
            method: $this->method($data['payment_type'] ?? null),
            paidAt: ! empty($data['created_at']) && strtolower((string) ($data['status'] ?? '')) === 'successful' ? CarbonImmutable::parse($data['created_at']) : null,
            providerStatus: mb_substr((string) ($data['status'] ?? ''), 0, 40),
            message: $this->safeMessage($data['processor_response'] ?? null, ''),
            metadata: $this->scalarMetadata($data['meta'] ?? null),
        );
    }

    public function verifyWebhookSignature(Request $request): bool
    {
        $expected = (string) ($this->config['secret_hash'] ?? '');
        $given = (string) $request->header('verif-hash', '');

        return $expected !== '' && $given !== '' && hash_equals($expected, $given);
    }

    public function parseWebhook(Request $request): WebhookNotification
    {
        $payload = json_decode($request->getContent(), true);
        $event = $payload['event'] ?? ($payload['event.type'] ?? null);

        if (! is_array($payload) || ! is_string($event) || ! is_array($payload['data'] ?? null)) {
            throw new InvalidArgumentException('Malformed Flutterwave event.');
        }

        $data = $payload['data'];
        $event = mb_substr($event, 0, 60);
        $kind = match (true) {
            str_starts_with($event, 'charge.') || $event === 'CARD_TRANSACTION' => WebhookNotification::CHARGE,
            str_starts_with(strtolower($event), 'refund') => WebhookNotification::REFUND,
            default => WebhookNotification::OTHER,
        };
        $id = isset($data['id']) && is_scalar($data['id']) ? (string) $data['id'] : null;
        $status = is_scalar($data['status'] ?? null) ? (string) $data['status'] : null;

        return new WebhookNotification(
            kind: $kind,
            eventType: $event,
            dedupeKey: $id !== null ? "{$event}:{$id}:".($status ?? '') : 'sha256:'.hash('sha256', $request->getContent()),
            reference: is_scalar($data['tx_ref'] ?? null) ? mb_substr((string) $data['tx_ref'], 0, 60) : null,
            transactionId: $kind === WebhookNotification::CHARGE ? $id : null,
            refundReference: $kind === WebhookNotification::REFUND ? $id : null,
            summary: array_filter([
                'status' => $status,
                'currency' => is_scalar($data['currency'] ?? null) ? (string) $data['currency'] : null,
                'amount' => is_scalar($data['amount'] ?? null) ? (string) $data['amount'] : null,
                'payment_type' => is_scalar($data['payment_type'] ?? null) ? (string) $data['payment_type'] : null,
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
        if ($providerTransactionId === null || ! ctype_digit($providerTransactionId)) {
            throw GatewayException::rejected($this->name(), 'Flutterwave refunds need the provider transaction id, which is not known for this payment.');
        }

        $response = $this->send('refund', fn ($http) => $http->post('/transactions/'.$providerTransactionId.'/refund', [
            'amount' => $amount->amount(),
            'comments' => mb_substr($reason, 0, 200),
        ]), false);

        if (! $response->successful() || $response->json('status') !== 'success') {
            throw GatewayException::rejected($this->name(), $this->safeMessage($response->json('message'), 'Flutterwave refused the refund.'));
        }

        $id = $response->json('data.id');

        return new GatewayRefund(is_scalar($id) ? (string) $id : null, $this->refundState((string) $response->json('data.status')), $this->safeMessage($response->json('message'), ''));
    }

    public function refundStatus(string $providerRefundReference): GatewayRefund
    {
        $response = $this->send('refund_status', fn ($http) => $http->get('/refunds/'.rawurlencode($providerRefundReference)), false);

        if (! $response->successful() || $response->json('status') !== 'success') {
            throw GatewayException::uncertain($this->name(), $this->safeMessage($response->json('message'), 'Flutterwave could not report the refund status.'));
        }

        return new GatewayRefund($providerRefundReference, $this->refundState((string) $response->json('data.status')));
    }

    private function option(string $method, string $currency): ?string
    {
        $options = self::OPTIONS[$method] ?? [];

        return $options[$currency] ?? $options['*'] ?? null;
    }

    private function status(string $status): PaymentStatus
    {
        return match (strtolower($status)) {
            'successful' => PaymentStatus::Successful,
            'failed' => PaymentStatus::Failed,
            'cancelled' => PaymentStatus::Cancelled,
            'pending' => PaymentStatus::Processing,
            default => PaymentStatus::Pending,
        };
    }

    private function refundState(string $status): RefundStatus
    {
        return match (strtolower($status)) {
            'completed', 'successful', 'processed' => RefundStatus::Processed,
            'failed', 'rejected' => RefundStatus::Failed,
            'pending', 'pending-approval', 'new' => RefundStatus::Pending,
            default => RefundStatus::Processing,
        };
    }

    private function method(mixed $type): ?string
    {
        return match (true) {
            $type === 'card' => 'card',
            is_string($type) && str_starts_with(strtolower($type), 'mobilemoney') => 'mobile_money',
            is_string($type) && $type !== '' => mb_substr($type, 0, 30),
            default => null,
        };
    }
}

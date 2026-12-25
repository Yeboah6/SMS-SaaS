<?php

namespace App\Services\Payments;

use App\Enums\Payments\WebhookEventStatus;
use App\Jobs\Payments\ProcessPaymentWebhook;
use App\Models\Finance\FeeCheckout;
use App\Models\Payments\PaymentAttempt;
use App\Models\Payments\PaymentWebhookEvent;
use App\Models\Payments\Refund;
use App\Models\Platform\School;
use App\Services\Finance\FeeCheckoutService;
use App\Services\Payments\Gateways\WebhookNotification;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Receives provider webhooks. The signature is checked against the raw body before anything is parsed or stored;
 * events are de-duplicated per provider, stored without secrets or raw payloads, acknowledged quickly and processed on
 * the queue. Processing never trusts the event: it re-verifies the transaction with the provider's API, so a forged,
 * replayed or out-of-order event cannot change anything on its own.
 */
class WebhookProcessingService
{
    public function __construct(
        private readonly PaymentGatewayManager $gateways,
        private readonly PaymentVerificationService $verification,
        private readonly RefundService $refunds,
        private readonly SchoolContext $context,
    ) {}

    public function receive(Request $request, string $provider): Response
    {
        try {
            $gateway = $this->gateways->forWebhook($provider);
        } catch (InvalidArgumentException) {
            return response('Not found.', 404);
        }

        if (! $gateway->isConfigured()) {
            Log::warning('payments.webhook_unconfigured', ['provider' => $provider]);

            return response('Not accepted.', 503);
        }

        $bodyHash = hash('sha256', $request->getContent());

        if (! $gateway->verifyWebhookSignature($request)) {
            $this->store($provider, 'invalid:'.$bodyHash, [
                'event_type' => 'unverified', 'signature_valid' => false, 'status' => WebhookEventStatus::Rejected,
                'error' => 'Invalid or missing signature.', 'ip_address' => $request->ip(),
            ]);
            Log::warning('payments.webhook_signature_invalid', ['provider' => $provider, 'ip' => $request->ip()]);

            return response('Invalid signature.', 401);
        }

        try {
            $notification = $gateway->parseWebhook($request);
        } catch (InvalidArgumentException) {
            $this->store($provider, 'malformed:'.$bodyHash, [
                'event_type' => 'malformed', 'signature_valid' => true, 'status' => WebhookEventStatus::Rejected,
                'error' => 'The event could not be read.', 'ip_address' => $request->ip(),
            ]);

            return response('Malformed event.', 400);
        }

        [$event, $created] = $this->store($provider, $notification->dedupeKey, [
            'event_type' => $notification->eventType,
            'reference' => $notification->reference,
            'provider_transaction_id' => $notification->transactionId,
            'signature_valid' => true,
            'status' => $notification->kind === WebhookNotification::OTHER ? WebhookEventStatus::Ignored : WebhookEventStatus::Received,
            'summary' => [...$notification->summary, 'kind' => $notification->kind, 'refund_reference' => $notification->refundReference],
            'ip_address' => $request->ip(),
        ]);

        if (! $created) {
            // A retry of an event we already have: acknowledge it, and only re-run it if it failed before.
            if (in_array($event->status, [WebhookEventStatus::Failed, WebhookEventStatus::Unmatched], true)) {
                $event->forceFill(['status' => WebhookEventStatus::Received, 'error' => null])->save();
                ProcessPaymentWebhook::dispatch($event->getKey());
            }

            return response('OK', 200);
        }

        if ($event->status === WebhookEventStatus::Received) {
            ProcessPaymentWebhook::dispatch($event->getKey());
        }

        return response('OK', 200);
    }

    /**
     * Processes a stored event (on the queue). Throws to let the queue retry when the provider could not be reached.
     */
    public function process(PaymentWebhookEvent $event): void
    {
        if (in_array($event->status, [WebhookEventStatus::Processed, WebhookEventStatus::Rejected, WebhookEventStatus::Ignored], true)) {
            return;
        }

        $event->forceFill(['status' => WebhookEventStatus::Processing, 'attempts' => $event->attempts + 1])->save();

        try {
            $status = $this->context->runAsPlatform(fn () => match ($event->summary['kind'] ?? null) {
                WebhookNotification::CHARGE => $this->charge($event),
                WebhookNotification::REFUND => $this->refund($event),
                default => WebhookEventStatus::Ignored,
            });
        } catch (Throwable $e) {
            $event->forceFill(['status' => WebhookEventStatus::Failed, 'error' => mb_substr(class_basename($e).': '.$e->getMessage(), 0, 250)])->save();
            Log::error('payments.webhook_failed', ['event' => $event->getKey(), 'provider' => $event->provider, 'error' => class_basename($e)]);

            throw $e;
        }

        $event->forceFill(['status' => $status, 'processed_at' => now(), 'error' => $status === WebhookEventStatus::Unmatched ? 'No matching payment attempt.' : null])->save();
    }

    private function charge(PaymentWebhookEvent $event): WebhookEventStatus
    {
        $attempt = null;

        if ($event->reference !== null) {
            $attempt = PaymentAttempt::query()->withoutSchoolScope()->where('provider', $event->provider)->where('reference', $event->reference)->first();
        }

        if ($attempt === null && $event->provider_transaction_id !== null) {
            $attempt = PaymentAttempt::query()->withoutSchoolScope()->where('provider', $event->provider)->where('provider_transaction_id', $event->provider_transaction_id)->first();
        }

        if ($attempt === null && $this->schoolFeeCheckout($event)) {
            return WebhookEventStatus::Processed;
        }

        if ($attempt === null) {
            Log::warning('payments.webhook_unmatched', ['provider' => $event->provider, 'reference' => $event->reference]);

            return WebhookEventStatus::Unmatched;
        }

        if ($attempt->provider_transaction_id === null && $event->provider_transaction_id !== null) {
            // Only a lookup hint: verification checks that the provider's record carries our reference.
            $attempt->forceFill(['provider_transaction_id' => $event->provider_transaction_id])->save();
        }

        $this->verification->verifyAttempt($attempt, 'webhook');

        return WebhookEventStatus::Processed;
    }

    /**
     * School-fee checkouts (Phase 11) share the provider accounts and this endpoint, but never the SaaS payment
     * records: the event is matched to a fee checkout by its FEE- reference and re-verified with the provider inside
     * that school's own context. Nothing here reaches the subscription engine.
     */
    private function schoolFeeCheckout(PaymentWebhookEvent $event): bool
    {
        if ($event->reference === null || ! str_starts_with($event->reference, 'FEE-')) {
            return false;
        }

        $checkout = FeeCheckout::query()->withoutSchoolScope()->where('provider', $event->provider)->where('reference', $event->reference)->first();
        $school = $checkout !== null ? School::query()->find($checkout->school_id) : null;

        if ($checkout === null || $school === null) {
            return false;
        }

        $this->context->runAs($school, function () use ($checkout, $event): void {
            $checkout = FeeCheckout::query()->whereKey($checkout->getKey())->firstOrFail();

            if ($checkout->provider_transaction_id === null && $event->provider_transaction_id !== null) {
                $checkout->forceFill(['provider_transaction_id' => $event->provider_transaction_id])->save();
            }

            app(FeeCheckoutService::class)->verify($checkout, 'webhook');
        });

        return true;
    }

    private function refund(PaymentWebhookEvent $event): WebhookEventStatus
    {
        $providerRefund = $event->summary['refund_reference'] ?? null;
        $refund = $providerRefund !== null
            ? Refund::query()->withoutSchoolScope()->where('provider', $event->provider)->where('provider_refund_reference', (string) $providerRefund)->first()
            : null;

        if ($refund === null) {
            return WebhookEventStatus::Unmatched;
        }

        $this->refunds->refresh($refund, 'webhook');

        return WebhookEventStatus::Processed;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{0: PaymentWebhookEvent, 1: bool}
     */
    private function store(string $provider, string $dedupeKey, array $attributes): array
    {
        $existing = PaymentWebhookEvent::query()->where('provider', $provider)->where('dedupe_key', $dedupeKey)->first();

        if ($existing !== null) {
            return [$existing, false];
        }

        try {
            $event = (new PaymentWebhookEvent)->forceFill([...$attributes, 'provider' => $provider, 'dedupe_key' => $dedupeKey, 'attempts' => 0, 'received_at' => now()]);
            $event->save();

            return [$event, true];
        } catch (UniqueConstraintViolationException) {
            return [PaymentWebhookEvent::query()->where('provider', $provider)->where('dedupe_key', $dedupeKey)->firstOrFail(), false];
        }
    }
}

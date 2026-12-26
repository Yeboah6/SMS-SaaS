<?php

namespace App\Contracts\Sms;

use App\Services\Sms\Data\SmsDeliveryReport;
use App\Services\Sms\Data\SmsPayload;
use App\Services\Sms\Data\SmsProviderConfig;
use App\Services\Sms\Data\SmsSubmission;
use Illuminate\Http\Request;

/**
 * Phase 13. One SMS gateway. Every provider adapter implements this contract and is listed in config/sms.php; the
 * sending, charging and delivery logic only ever talks to this interface, so a provider can be added or changed
 * without touching it.
 *
 * Rules for adapters:
 * - Never throw for an answer from the provider: turn it into an SmsSubmission (accepted, rejected, or failed with
 *   "retryable" when trying again later may work: timeouts, connection errors, 5xx, rate limits).
 * - Never log credentials, whole request headers or the message text.
 * - Pass the payload's reference to the provider as the client reference where the provider supports it, so a retry
 *   after a timeout can be recognised by the provider.
 */
interface SmsProvider
{
    public function __construct(SmsProviderConfig $config);

    /** Human name of the adapter, for the administration screens. */
    public static function label(): string;

    /**
     * The credential fields this provider needs, key => label. Their values are stored encrypted.
     *
     * @return array<string, string>
     */
    public static function credentialFields(): array;

    /**
     * Characters per segment: [single message, each part of a long message] for both encodings. Providers that bill
     * differently from the GSM standard override this.
     *
     * @return array{gsm7: array{0: int, 1: int}, ucs2: array{0: int, 1: int}}
     */
    public function segmentLimits(): array;

    public function send(SmsPayload $message): SmsSubmission;

    public function supportsBulk(): bool;

    /**
     * Several messages in one request where the provider supports it. Returns one submission per message, with the
     * same keys.
     *
     * @param  array<int|string, SmsPayload>  $messages
     * @return array<int|string, SmsSubmission>
     */
    public function sendBulk(array $messages): array;

    public function supportsDeliveryReports(): bool;

    /** Asks the provider for a message's delivery status; null when the provider cannot tell. */
    public function fetchStatus(string $providerMessageId): ?SmsDeliveryReport;

    /** Whether a delivery-report request really comes from the provider (signature, shared secret). */
    public function verifyWebhook(Request $request): bool;

    /**
     * The delivery reports in a verified webhook request.
     *
     * @return array<int, SmsDeliveryReport>
     *
     * @throws \InvalidArgumentException when the body cannot be read
     */
    public function parseWebhook(Request $request): array;
}

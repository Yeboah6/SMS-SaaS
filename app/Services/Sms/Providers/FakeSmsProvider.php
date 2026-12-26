<?php

namespace App\Services\Sms\Providers;

use App\Contracts\Sms\SmsProvider;
use App\Enums\Sms\SmsDeliveryStatus;
use App\Services\Sms\Data\SmsDeliveryReport;
use App\Services\Sms\Data\SmsPayload;
use App\Services\Sms\Data\SmsProviderConfig;
use App\Services\Sms\Data\SmsSubmission;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Phase 13. The test adapter. It never contacts a network: messages are kept in FakeSmsOutbox and answered as the test
 * (or, in development, "accepted") says. It behaves like a real adapter in every other way, including signed delivery
 * reports: POST /webhooks/sms/{provider} with header X-Fake-Signature = hex HMAC-SHA256 of the body with the provider's
 * webhook secret, and a body {"events": [{"id", "message_id", "status", "occurred_at", "error"}]}.
 *
 * It can be configured in development to try the screens. It is refused in production (config sms.test_drivers).
 */
class FakeSmsProvider implements SmsProvider
{
    public function __construct(private readonly SmsProviderConfig $config) {}

    public static function label(): string
    {
        return 'Test adapter (sends nothing)';
    }

    public static function credentialFields(): array
    {
        return ['api_key' => 'API key'];
    }

    public function segmentLimits(): array
    {
        return ['gsm7' => [160, 153], 'ucs2' => [70, 67]];
    }

    public function send(SmsPayload $message): SmsSubmission
    {
        if ($this->config->credential('api_key') === null) {
            return SmsSubmission::rejected('The provider has no API key.');
        }

        return app(FakeSmsOutbox::class)->answer($message);
    }

    public function supportsBulk(): bool
    {
        return true;
    }

    public function sendBulk(array $messages): array
    {
        return array_map(fn (SmsPayload $m) => $this->send($m), $messages);
    }

    public function supportsDeliveryReports(): bool
    {
        return $this->config->deliveryReports;
    }

    public function fetchStatus(string $providerMessageId): ?SmsDeliveryReport
    {
        $status = app(FakeSmsOutbox::class)->statuses[$providerMessageId] ?? null;

        return $status ? new SmsDeliveryReport($providerMessageId, $status, null, CarbonImmutable::now()) : null;
    }

    public function verifyWebhook(Request $request): bool
    {
        $secret = $this->config->webhookSecret;
        $signature = (string) $request->header('X-Fake-Signature', '');

        return $secret !== null && $secret !== '' && $signature !== ''
            && hash_equals(hash_hmac('sha256', $request->getContent(), $secret), $signature);
    }

    public function parseWebhook(Request $request): array
    {
        $body = json_decode($request->getContent(), true);

        if (! is_array($body) || ! is_array($body['events'] ?? null)) {
            throw new InvalidArgumentException('Unreadable delivery report.');
        }

        $reports = [];

        foreach ($body['events'] as $event) {
            $id = is_array($event) ? ($event['message_id'] ?? null) : null;

            if (! is_string($id) || $id === '' || strlen($id) > 120) {
                throw new InvalidArgumentException('A delivery report has no message id.');
            }

            $reports[] = new SmsDeliveryReport(
                $id,
                match ($event['status'] ?? null) {
                    'delivered' => SmsDeliveryStatus::Delivered,
                    'undelivered', 'failed', 'rejected' => SmsDeliveryStatus::Undelivered,
                    'expired' => SmsDeliveryStatus::Expired,
                    'sent', 'queued', 'pending', 'accepted' => SmsDeliveryStatus::Pending,
                    default => SmsDeliveryStatus::Unknown,
                },
                isset($event['id']) ? mb_substr((string) $event['id'], 0, 100) : null,
                isset($event['occurred_at']) ? rescue(fn () => CarbonImmutable::parse((string) $event['occurred_at']), null, false) : null,
                isset($event['error']) ? mb_substr((string) $event['error'], 0, 200) : null,
            );
        }

        return $reports;
    }
}

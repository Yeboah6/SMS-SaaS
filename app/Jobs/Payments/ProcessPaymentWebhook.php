<?php

namespace App\Jobs\Payments;

use App\Enums\Payments\WebhookEventStatus;
use App\Models\Payments\PaymentWebhookEvent;
use App\Services\Payments\WebhookProcessingService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Processes a stored, signature-checked provider event outside the webhook request, so the provider gets its 200
 * quickly. The event itself is never trusted: processing re-verifies the transaction with the provider's API.
 */
class ProcessPaymentWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public readonly int $eventId) {}

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [60, 300, 900, 1800];
    }

    public function handle(WebhookProcessingService $service): void
    {
        $event = PaymentWebhookEvent::query()->find($this->eventId);

        if ($event !== null) {
            $service->process($event);
        }
    }

    public function failed(?Throwable $exception): void
    {
        PaymentWebhookEvent::query()->whereKey($this->eventId)
            ->update(['status' => WebhookEventStatus::Failed->value, 'error' => 'Processing failed after retries.', 'updated_at' => now()]);
    }
}

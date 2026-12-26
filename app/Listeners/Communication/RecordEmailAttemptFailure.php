<?php

namespace App\Listeners\Communication;

use App\Enums\Communication\DeliveryStatus;
use App\Models\Communication\NotificationDelivery;
use App\Notifications\Communication\SchoolEmail;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Phase 12. Counts a failed attempt to email a school message and keeps the latest error. The delivery stays queued
 * while the queue retries; SchoolEmail::failed() marks it failed when the retries run out.
 */
class RecordEmailAttemptFailure
{
    public function __construct(private readonly SchoolContext $context) {}

    public function handle(NotificationFailed $event): void
    {
        if (! $event->notification instanceof SchoolEmail || $this->context->id() !== $event->notification->schoolId()) {
            return;
        }

        $exception = $event->data['exception'] ?? null;

        NotificationDelivery::query()->whereKey($event->notification->deliveryId)->where('status', DeliveryStatus::Queued->value)->update([
            'attempts' => DB::raw('attempts + 1'),
            'error' => $exception instanceof Throwable ? mb_substr(class_basename($exception).': '.$exception->getMessage(), 0, 500) : 'The mail transport reported a failure.',
            'updated_at' => now(),
        ]);
    }
}

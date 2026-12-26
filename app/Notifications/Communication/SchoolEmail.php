<?php

namespace App\Notifications\Communication;

use App\Enums\Communication\DeliveryStatus;
use App\Jobs\Middleware\RestoreNotificationSchoolContext;
use App\Models\Communication\NotificationDelivery;
use App\Models\Platform\School;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Phase 12. A school message sent by email through the queue. The school travels with the job and is restored before
 * sending (RestoreNotificationSchoolContext). The delivery row becomes "sent" only after the mailer has handed the
 * message to the mail transport (afterSending), and "failed" when the job gives up (failed); a failure is never
 * recorded as sent. Dispatched after the surrounding transaction commits, so a rolled-back action sends nothing.
 */
class SchoolEmail extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @param  array<int, string>  $lines
     */
    public function __construct(
        public readonly int $schoolIdValue,
        public readonly int $deliveryId,
        private readonly string $subject,
        private readonly array $lines,
        private readonly ?string $actionText = null,
        private readonly ?string $actionUrl = null,
    ) {
        $this->afterCommit();
    }

    public function schoolId(): int
    {
        return $this->schoolIdValue;
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * @return array<int, object>
     */
    public function middleware(object $notifiable, string $channel): array
    {
        return [new RestoreNotificationSchoolContext];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject($this->subject)->greeting('Hello,');

        foreach ($this->lines as $line) {
            $mail->line($line);
        }

        if ($this->actionText !== null && $this->actionUrl !== null) {
            $mail->action($this->actionText, $this->actionUrl);
        }

        return $mail;
    }

    /** Runs inside the restored school context, after the mailer accepted the message. */
    public function afterSending(object $notifiable, string $channel, mixed $response): void
    {
        NotificationDelivery::query()->whereKey($this->deliveryId)->where('status', DeliveryStatus::Queued->value)->update([
            'status' => DeliveryStatus::Sent->value,
            'sent_at' => now(),
            'attempts' => DB::raw('attempts + 1'),
            'error' => null,
            'updated_at' => now(),
        ]);
    }

    /** Called by the queue when every attempt has failed. The worker has no school context here, so it is set. */
    public function failed(Throwable $exception): void
    {
        $school = School::query()->find($this->schoolIdValue);

        if ($school === null) {
            return;
        }

        app(SchoolContext::class)->runAs($school, fn () => NotificationDelivery::query()->whereKey($this->deliveryId)
            ->where('status', '!=', DeliveryStatus::Sent->value)
            ->update([
                'status' => DeliveryStatus::Failed->value,
                'failed_at' => now(),
                'error' => mb_substr(class_basename($exception).': '.$exception->getMessage(), 0, 500),
                'updated_at' => now(),
            ]));
    }
}

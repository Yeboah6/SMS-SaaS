<?php

namespace App\Services\Sms;

use App\Enums\Communication\DeliveryStatus;
use App\Enums\Sms\SmsBatchStatus;
use App\Enums\Sms\SmsDeliveryStatus;
use App\Enums\Sms\SmsMessageStatus;
use App\Jobs\Sms\SendSmsMessage;
use App\Models\Communication\NotificationDelivery;
use App\Models\Sms\SmsBatch;
use App\Models\Sms\SmsMessage;
use App\Models\Sms\SmsProvider;
use App\Models\Subscriptions\SmsWalletTransaction;
use App\Services\Sms\Data\SmsPayload;
use App\Services\Sms\Data\SmsSubmission;
use App\Services\Subscriptions\SmsWalletService;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Phase 13. Hands one queued text to its provider (from the SendSmsMessage job, inside the message's school).
 *
 * Charging policy:
 * 1. The message's credits (segments x credits per segment) are taken from the wallet, under the wallet lock, in the
 *    same transaction that marks the message "sending". A school without enough credits gets "skipped: not enough
 *    credits" and nothing is sent. The charge has the message's reference, so it happens once.
 * 2. Accepted by the provider: "submitted" (not "delivered"; only a delivery report says that). The credits stay
 *    charged, also if a report later says undelivered, unless the platform policy returns those (refund_undelivered).
 * 3. Refused by the provider, or not reachable after the provider's number of attempts: "failed", and the credits are
 *    returned (a "refund" ledger entry, once).
 *
 * Only one worker can send a message: the row is locked and must still be "queued". Retries are dispatched again with
 * the provider's back-off; the charge is not repeated.
 */
class SmsSender
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly SmsProviderManager $providers,
        private readonly SmsWalletService $wallet,
        private readonly SmsSettings $settings,
    ) {}

    public function send(int $messageId): void
    {
        $school = $this->context->schoolOrFail();

        $claimed = DB::transaction(function () use ($school, $messageId) {
            $message = SmsMessage::query()->whereKey($messageId)->lockForUpdate()->first();

            if ($message === null || $message->status !== SmsMessageStatus::Queued) {
                return null;
            }

            $provider = $message->sms_provider_id ? SmsProvider::query()->find($message->sms_provider_id) : null;

            if ($provider === null || ! $provider->is_active || ! isset($this->providers->drivers()[$provider->driver])) {
                $this->finish($message, SmsMessageStatus::Skipped, 'The SMS provider is no longer available.');

                return null;
            }

            if ($message->charged_credits === 0) {
                try {
                    $this->wallet->consume($school, $message->credits, [
                        'reference' => $this->chargeReference($message),
                        'description' => 'SMS '.$message->public_id.' ('.$message->segments.' segment'.($message->segments === 1 ? '' : 's').')',
                    ]);
                } catch (ValidationException) {
                    $this->finish($message, SmsMessageStatus::Skipped, 'Not enough SMS credits.');

                    return null;
                }
            }

            $message->forceFill(['status' => SmsMessageStatus::Sending, 'attempts' => $message->attempts + 1, 'charged_credits' => $message->credits])->save();

            return [$message, $provider];
        });

        if ($claimed === null) {
            return;
        }

        [$message, $provider] = $claimed;

        try {
            $submission = $this->providers->adapter($provider)->send(new SmsPayload($message->phone, $message->body, $provider->sender_id, $message->public_id));
        } catch (Throwable $e) {
            // An adapter should not throw; treat anything unexpected as "try again later". Never log the text or number.
            Log::warning('sms.provider_exception', ['message' => $message->public_id, 'provider' => $provider->driver, 'error' => class_basename($e)]);
            $submission = SmsSubmission::failed('The provider could not be reached ('.class_basename($e).').');
        }

        $this->record($message, $provider, $submission);
    }

    private function record(SmsMessage $message, SmsProvider $provider, SmsSubmission $submission): void
    {
        DB::transaction(function () use ($message, $provider, $submission) {
            $message = SmsMessage::query()->whereKey($message->getKey())->lockForUpdate()->firstOrFail();

            if ($message->status !== SmsMessageStatus::Sending) {
                return;
            }

            if ($submission->accepted) {
                $message->forceFill([
                    'status' => SmsMessageStatus::Submitted,
                    'provider_message_id' => $submission->providerMessageId,
                    'delivery_status' => $submission->deliveryStatus ?? SmsDeliveryStatus::Pending,
                    'delivered_at' => $submission->deliveryStatus === SmsDeliveryStatus::Delivered ? now() : null,
                    'submitted_at' => now(),
                    'failure_reason' => null,
                ])->save();
                $this->updateDelivery($message, DeliveryStatus::Sent, null);
                $this->countBatch($message);

                return;
            }

            if ($submission->retryable && $message->attempts < max(1, (int) $provider->max_attempts)) {
                // Back in the queue; the charge stays (it is not taken again) and is returned if every attempt fails.
                $message->forceFill(['status' => SmsMessageStatus::Queued, 'failure_reason' => $submission->error])->save();
                SendSmsMessage::dispatch($message->getKey())->delay(now()->addSeconds(max(1, (int) $provider->retry_backoff_seconds) * $message->attempts));

                return;
            }

            $this->finish($message, SmsMessageStatus::Failed, $submission->error ?? 'The provider did not accept the message.');
        });
    }

    /**
     * Ends a message that was not accepted. Its credits, if charged, are returned. Also used by delivery reports when
     * the policy returns the credits of undelivered messages.
     */
    public function finish(SmsMessage $message, SmsMessageStatus $status, string $reason): void
    {
        $message->forceFill([
            'status' => $status,
            'failure_reason' => mb_substr($reason, 0, 250),
            'failed_at' => $status === SmsMessageStatus::Failed ? now() : $message->failed_at,
        ])->save();

        $this->returnCredits($message, $status === SmsMessageStatus::Failed ? 'Returned: the provider did not accept the message' : 'Returned: the message was not sent');
        $this->updateDelivery($message, $status === SmsMessageStatus::Skipped ? DeliveryStatus::Skipped : DeliveryStatus::Failed, $reason);
        $this->countBatch($message);
    }

    /** Returns a message's charged credits once (refund ledger entry with a reference derived from the charge). */
    public function returnCredits(SmsMessage $message, string $description): void
    {
        if ($message->charged_credits <= 0 || $message->refunded_credits > 0) {
            return;
        }

        $charge = SmsWalletTransaction::query()->where('reference', $this->chargeReference($message))->first();

        if ($charge === null) {
            return;
        }

        $this->wallet->refund($this->context->schoolOrFail(), $charge, $description.' ('.$message->public_id.')');
        $message->forceFill(['refunded_credits' => $message->charged_credits])->save();
    }

    public function chargeReference(SmsMessage $message): string
    {
        return 'sms:'.$message->public_id;
    }

    private function updateDelivery(SmsMessage $message, DeliveryStatus $status, ?string $error): void
    {
        if ($message->notification_delivery_id === null) {
            return;
        }

        NotificationDelivery::query()->whereKey($message->notification_delivery_id)->first()?->forceFill([
            'status' => $status,
            'attempts' => $message->attempts,
            'error' => $error ? mb_substr($error, 0, 500) : null,
            'sent_at' => $status === DeliveryStatus::Sent ? now() : null,
            'failed_at' => $status === DeliveryStatus::Failed ? now() : null,
        ])->save();
    }

    private function countBatch(SmsMessage $message): void
    {
        if ($message->sms_batch_id === null) {
            return;
        }

        $column = match ($message->status) {
            SmsMessageStatus::Submitted => 'submitted_count',
            SmsMessageStatus::Failed => 'failed_count',
            default => 'skipped_count',
        };

        SmsBatch::query()->whereKey($message->sms_batch_id)->increment($column);
        $batch = SmsBatch::query()->whereKey($message->sms_batch_id)->first();

        if ($batch !== null && $batch->status === SmsBatchStatus::Sending
            && $batch->submitted_count + $batch->failed_count + $batch->skipped_count >= $batch->recipient_count) {
            $batch->forceFill(['status' => SmsBatchStatus::Completed, 'completed_at' => now()])->save();
        }
    }
}

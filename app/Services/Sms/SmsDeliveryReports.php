<?php

namespace App\Services\Sms;

use App\Enums\Sms\SmsDeliveryStatus;
use App\Enums\Sms\SmsEventStatus;
use App\Enums\Sms\SmsMessageStatus;
use App\Models\Platform\School;
use App\Models\Sms\SmsDeliveryEvent;
use App\Models\Sms\SmsMessage;
use App\Models\Sms\SmsProvider;
use App\Services\Sms\Data\SmsDeliveryReport;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 13. Delivery reports, from webhooks or from asking the provider.
 *
 * - A webhook counts only if the provider's adapter verifies its signature with that provider's webhook secret.
 *   Rejected and unreadable requests are recorded (rejected, with the IP) and logged as warnings; nothing changes.
 * - Each report is recorded once (dedupe key: the provider's event id, or a hash of the report), so a repeated webhook
 *   changes nothing. It is matched to a message by the provider and the provider's message id; a report for an
 *   unknown id is recorded as unmatched.
 * - A final status (delivered, undelivered, expired) is never changed by a later report; later reports are kept as
 *   history ("ignored").
 * - Undelivered or expired messages keep their charge unless the platform policy returns those credits.
 */
class SmsDeliveryReports
{
    public function __construct(
        private readonly SmsProviderManager $providers,
        private readonly SchoolContext $context,
        private readonly SmsSender $sender,
        private readonly SmsSettings $settings,
    ) {}

    public function receive(Request $request, string $providerId): Response
    {
        $provider = SmsProvider::query()->where('public_id', strtolower($providerId))->first();

        if ($provider === null) {
            return response('Not found.', 404);
        }

        try {
            $adapter = $this->providers->adapter($provider);
        } catch (InvalidArgumentException) {
            return response('Not accepted.', 503);
        }

        $bodyHash = hash('sha256', $request->getContent());

        if (! $provider->delivery_reports_enabled || ! $adapter->verifyWebhook($request)) {
            $this->event($provider, 'invalid:'.$bodyHash, ['status' => SmsEventStatus::Rejected, 'signature_valid' => false,
                'error' => $provider->delivery_reports_enabled ? 'Invalid or missing signature.' : 'Delivery reports are switched off for this provider.', 'ip_address' => $request->ip()]);
            Log::warning('sms.webhook_rejected', ['provider' => $provider->public_id, 'ip' => $request->ip()]);

            return response('Invalid signature.', 401);
        }

        try {
            $reports = $adapter->parseWebhook($request);
        } catch (InvalidArgumentException) {
            $this->event($provider, 'malformed:'.$bodyHash, ['status' => SmsEventStatus::Rejected, 'signature_valid' => true, 'error' => 'The report could not be read.', 'ip_address' => $request->ip()]);

            return response('Malformed report.', 400);
        }

        foreach ($reports as $report) {
            $this->apply($provider, $report, $request->ip());
        }

        return response('OK', 200);
    }

    /** Asks the provider for a message's status (reconciliation, scheduled checks). Returns the status after it. */
    public function refresh(SmsMessage $message): ?SmsDeliveryStatus
    {
        $provider = $message->sms_provider_id ? SmsProvider::query()->find($message->sms_provider_id) : null;

        if ($provider === null || $message->provider_message_id === null || $message->status !== SmsMessageStatus::Submitted) {
            return $message->delivery_status;
        }

        $message->forceFill(['delivery_checked_at' => now()])->save();
        $adapter = $this->providers->adapter($provider);
        $report = $adapter->supportsDeliveryReports() ? $adapter->fetchStatus($message->provider_message_id) : null;

        if ($report !== null) {
            // The message is already known (and this may run inside its school), so it is not looked up again.
            $this->apply($provider, $report, null, 'poll:'.$message->getKey().':'.$report->status->value, $message);
        }

        return $message->refresh()->delivery_status;
    }

    private function apply(SmsProvider $provider, SmsDeliveryReport $report, ?string $ip, ?string $dedupe = null, ?SmsMessage $message = null): void
    {
        $dedupe ??= 'provider:'.$provider->getKey().':'.($report->eventId ?? hash('sha256', $report->providerMessageId.'|'.$report->status->value.'|'.$report->occurredAt?->toIso8601String()));
        // A webhook names no school: the message is found by this provider and its message id, across schools.
        $message ??= $this->context->runAsPlatform(fn () => SmsMessage::query()->withoutSchoolScope()
            ->where('sms_provider_id', $provider->getKey())->where('provider_message_id', $report->providerMessageId)->first());

        $event = $this->event($provider, $dedupe, [
            'provider_message_id' => $report->providerMessageId,
            'sms_message_id' => $message?->getKey(),
            'school_id' => $message?->school_id,
            'reported_status' => $report->status,
            'status' => $message ? SmsEventStatus::Processed : SmsEventStatus::Unmatched,
            'signature_valid' => true,
            'error' => $message ? ($report->error ? mb_substr($report->error, 0, 250) : null) : 'No message has this provider reference.',
            'ip_address' => $ip,
            'occurred_at' => $report->occurredAt,
        ]);

        if ($event === null || $message === null) {
            return;
        }

        $school = School::query()->find($message->school_id);

        $changed = $this->context->runAs($school, fn () => DB::transaction(function () use ($message, $report) {
            $message = SmsMessage::query()->whereKey($message->getKey())->lockForUpdate()->first();

            if ($message === null || $message->status !== SmsMessageStatus::Submitted || ($message->delivery_status?->isFinal() ?? false)
                || $report->status === SmsDeliveryStatus::Unknown || $report->status === $message->delivery_status) {
                return false;
            }

            $message->forceFill([
                'delivery_status' => $report->status,
                'delivered_at' => $report->status === SmsDeliveryStatus::Delivered ? ($report->occurredAt ?? now()) : $message->delivered_at,
                'failure_reason' => in_array($report->status, [SmsDeliveryStatus::Undelivered, SmsDeliveryStatus::Expired], true) ? ($report->error ?? 'Reported '.$report->status->value.' by the provider.') : $message->failure_reason,
                'delivery_checked_at' => now(),
            ])->save();

            if (in_array($report->status, [SmsDeliveryStatus::Undelivered, SmsDeliveryStatus::Expired], true) && $this->settings->refundUndelivered()) {
                $this->sender->returnCredits($message, 'Returned: reported '.$report->status->value);
            }

            return true;
        }));

        if (! $changed) {
            $event->forceFill(['status' => SmsEventStatus::Ignored, 'processed_at' => now()])->save();

            return;
        }

        $event->forceFill(['processed_at' => now()])->save();
    }

    /**
     * Records a report once. Returns null when the same report was already recorded.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function event(SmsProvider $provider, string $dedupe, array $attributes): ?SmsDeliveryEvent
    {
        try {
            $event = (new SmsDeliveryEvent)->forceFill(['sms_provider_id' => $provider->getKey(), 'provider' => $provider->driver, 'dedupe_key' => mb_substr($dedupe, 0, 150)] + $attributes);
            $event->save();

            return $event;
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }
}

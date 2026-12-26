<?php

namespace App\Services\Sms;

use App\Enums\Sms\SmsEncoding;
use App\Enums\Sms\SmsMessageStatus;
use App\Jobs\Sms\SendSmsMessage;
use App\Models\Platform\School;
use App\Models\Sms\SmsMessage;
use App\Models\Sms\SmsProvider;
use App\Services\Sms\Data\SmsDraft;
use App\Services\Subscriptions\EntitlementService;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Phase 13. Queues texts. Every SMS of the application goes through here (automatic messages through
 * SchoolNotifier and FamilyMessages, bulk sends through BulkSmsService), so the same checks apply to all of them:
 *
 * - a provider is set up and the school's subscription currently grants access;
 * - the number is a usable mobile number;
 * - the text is counted in segments with the provider's rules, and its cost worked out from the platform policy;
 * - with a dedupe key, the same message is never queued twice for the same number (database unique index).
 *
 * Credits are not touched here: SmsSender charges them when the message is handed to the provider.
 */
class SmsDispatcher
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly SmsProviderManager $providers,
        private readonly EntitlementService $entitlements,
        private readonly SmsSettings $settings,
    ) {}

    /** Why the school cannot send SMS right now, or null when it can. */
    public function unavailableReason(?School $school = null): ?string
    {
        $school ??= $this->context->schoolOrFail();

        if (! $this->providers->available()) {
            return 'SMS is not available yet: no SMS provider has been set up.';
        }

        if (! $this->entitlements->for($school)->grantsAccess) {
            return 'SMS cannot be sent while the school\'s subscription is not active.';
        }

        return null;
    }

    /**
     * Segments and credits of a text with the current provider's rules.
     *
     * @return array{encoding: SmsEncoding, characters: int, segments: int, perSegment: int, credits: int}
     */
    public function measure(string $text, ?SmsProvider $provider = null): array
    {
        $provider ??= $this->providers->current();
        $limits = $provider ? $this->providers->adapter($provider)->segmentLimits() : null;
        $analysis = SmsSegmenter::analyse($text, $limits);

        return $analysis + ['credits' => $analysis['segments'] * $this->settings->creditsPerSegment()];
    }

    /** An automatic message as one short text: "Subject: body", shortened to the policy's longest automatic SMS. */
    public function automaticText(string $subject, string $body): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', trim($subject).': '.trim($body)) ?? '');
        $provider = $this->providers->current();

        return SmsSegmenter::fit($text, (int) $this->settings->get('automatic_max_segments'), $provider ? $this->providers->adapter($provider)->segmentLimits() : null);
    }

    /**
     * Queues one text. Returns null when the same message was already queued for this number.
     *
     * @throws SmsUnavailable with the reason when it cannot be sent
     */
    public function queue(SmsDraft $draft): ?SmsMessage
    {
        $school = $this->context->schoolOrFail();

        if (($reason = $this->unavailableReason($school)) !== null) {
            throw new SmsUnavailable($reason);
        }

        $phone = PhoneNumber::normalize($draft->phone);

        if ($phone === null) {
            throw new SmsUnavailable('No usable mobile number.');
        }

        $body = trim($draft->body);

        if ($body === '') {
            throw new SmsUnavailable('The message is empty.');
        }

        $provider = $this->providers->current();
        $measure = $this->measure($body, $provider);

        try {
            $message = (new SmsMessage)->forceFill([
                'school_id' => $school->getKey(),
                'sms_batch_id' => $draft->batch?->getKey(),
                'notification_delivery_id' => $draft->delivery?->getKey(),
                'sms_provider_id' => $provider->getKey(),
                'user_id' => $draft->user?->getKey(),
                'recipient_type' => $draft->recipientType,
                'recipient_id' => $draft->recipientId,
                'recipient_name' => $draft->recipientName ? mb_substr($draft->recipientName, 0, 150) : null,
                'phone' => $phone,
                'category' => $draft->category,
                'event' => mb_substr($draft->event, 0, 60),
                'body' => $body,
                'encoding' => $measure['encoding'],
                'segments' => $measure['segments'],
                'credits' => $measure['credits'],
                'status' => SmsMessageStatus::Queued,
                'dedupe_key' => $draft->dedupeKey,
                'source_type' => $draft->source?->getMorphClass(),
                'source_id' => $draft->source?->getKey(),
                'created_by' => $draft->createdBy?->getKey(),
                'queued_at' => now(),
            ]);
            $message->save();
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        SendSmsMessage::dispatch($message->getKey());

        return $message;
    }
}

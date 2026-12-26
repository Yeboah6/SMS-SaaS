<?php

namespace App\Services\Communication;

use App\Enums\Communication\CommunicationChannel;
use App\Enums\Communication\DeliveryStatus;
use App\Models\Communication\NotificationDelivery;
use App\Models\Platform\School;
use App\Models\User;
use App\Notifications\Communication\SchoolEmail;
use App\Notifications\Communication\SchoolNotice;
use App\Services\Onboarding\SchoolDomainService;
use App\Services\Sms\Data\SmsDraft;
use App\Services\Sms\SmsContacts;
use App\Services\Sms\SmsDispatcher;
use App\Services\Sms\SmsUnavailable;
use App\Services\Tenancy\SchoolContext;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Phase 12. Sends school messages through the existing Laravel notification system, one recipient and channel at a
 * time, and keeps a delivery row for each:
 *
 * - In the app: stored at once (SchoolNotice through SchoolDatabaseChannel) and recorded as sent.
 * - Email: queued (SchoolEmail); the row stays "queued" until the mailer accepts the message, and becomes "failed" if
 *   every attempt fails. A member without an email address is recorded as skipped.
 * - SMS (Phase 13): queued through SmsDispatcher to the member's mobile number (SmsContacts), charged to the school's
 *   SMS wallet when it is handed to the provider. The row stays "queued" until the provider accepts it ("sent" means
 *   accepted, not delivered; the SMS log has the delivery status). When the school cannot send SMS (no provider, no
 *   active subscription) the SMS is not logged per person and is counted as "sms_unavailable"; a member without a
 *   usable number is recorded as skipped.
 *
 * The delivery row is claimed before anything is sent; with a dedupe key the unique index refuses a second claim, so a
 * repeated event never sends the same message twice. Runs inside a school context; recipients who are not active
 * members are passed over by the callers (see PortalRecipients and AudienceResolver).
 */
class SchoolNotifier
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly NotificationPreferences $preferences,
        private readonly SchoolDomainService $domains,
        private readonly SmsDispatcher $sms,
        private readonly SmsContacts $contacts,
    ) {}

    /**
     * @param  iterable<User>  $recipients
     * @param  Closure(User): array{subject: string, body: string, url?: string|null}  $render
     * @return array{in_app: int, email: int, sms: int, skipped: int, duplicates: int, sms_unavailable: int}
     */
    public function send(OutgoingMessage $message, iterable $recipients, Closure $render): array
    {
        $school = $this->context->schoolOrFail();
        $counts = ['in_app' => 0, 'email' => 0, 'sms' => 0, 'skipped' => 0, 'duplicates' => 0, 'sms_unavailable' => 0];
        $seen = [];
        $smsUnavailable = null;

        foreach ($recipients as $user) {
            if (! $user instanceof User || isset($seen[$user->getKey()]) || ! $user->isActive()) {
                continue;
            }

            $seen[$user->getKey()] = true;
            $channels = $this->preferences->channelsFor($user, $message->category, $message->audience);

            if ($message->channels !== null) {
                $channels = array_values(array_filter($channels, fn (CommunicationChannel $c) => in_array($c, $message->channels, true)));
            }

            if ($channels === []) {
                continue;
            }

            $text = $render($user);
            $subject = mb_substr(trim($text['subject']), 0, 200);
            $body = trim($text['body']);
            $url = array_key_exists('url', $text) ? $text['url'] : $message->url;

            foreach ($channels as $channel) {
                if ($channel === CommunicationChannel::Sms && ($smsUnavailable ??= ($this->sms->unavailableReason($school) ?? '')) !== '') {
                    $counts['sms_unavailable']++;

                    continue;
                }

                $delivery = $this->claim($message, $user, $channel, $subject);

                if ($delivery === null) {
                    $counts['duplicates']++;

                    continue;
                }

                match ($channel) {
                    CommunicationChannel::InApp => $this->inApp($delivery, $message, $user, $subject, $body, $school->getKey(), $url),
                    CommunicationChannel::Email => $this->email($delivery, $message, $user, $subject, $body, $school, $url),
                    CommunicationChannel::Sms => $this->textMessage($delivery, $message, $user, $subject, $body),
                };

                $counts[match ($delivery->status) {
                    DeliveryStatus::Skipped => 'skipped',
                    default => $channel->value,
                }]++;
            }
        }

        return $counts;
    }

    private function claim(OutgoingMessage $message, User $user, CommunicationChannel $channel, string $subject): ?NotificationDelivery
    {
        try {
            $delivery = (new NotificationDelivery)->forceFill([
                'user_id' => $user->getKey(),
                'channel' => $channel,
                'category' => $message->category,
                'event' => $message->event,
                'subject' => $subject,
                'status' => DeliveryStatus::Queued,
                'dedupe_key' => $message->dedupeKey,
                'source_type' => $message->source?->getMorphClass(),
                'source_id' => $message->source?->getKey(),
                'queued_at' => now(),
            ]);
            $delivery->save();

            return $delivery;
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    private function inApp(NotificationDelivery $delivery, OutgoingMessage $message, User $user, string $subject, string $body, int $schoolId, ?string $url): void
    {
        $notice = new SchoolNotice($schoolId, $message->category, $message->event, $subject, Str::limit($body, 600), $url);
        $notice->id = (string) Str::uuid();
        $user->notifyNow($notice);

        $delivery->forceFill(['status' => DeliveryStatus::Sent, 'notification_id' => $notice->id, 'attempts' => 1, 'sent_at' => now()])->save();
    }

    private function email(NotificationDelivery $delivery, OutgoingMessage $message, User $user, string $subject, string $body, School $school, ?string $path): void
    {
        if (! filter_var((string) $user->email, FILTER_VALIDATE_EMAIL)) {
            $this->skip($delivery, 'The account has no usable email address.');

            return;
        }

        $url = $path !== null ? $this->domains->schoolUrl($school, $path) : null;
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $body) ?: []), fn (string $l) => $l !== ''));

        $user->notify(new SchoolEmail($school->getKey(), $delivery->getKey(), $subject, $lines, $url !== null ? ($message->actionText ?? 'Open') : null, $url));
    }

    /** Phase 13: one short text to the member's mobile number; SmsSender updates the delivery row. */
    private function textMessage(NotificationDelivery $delivery, OutgoingMessage $message, User $user, string $subject, string $body): void
    {
        $contact = $this->contacts->forUser($user, $message->audience);

        try {
            $queued = $this->sms->queue(new SmsDraft(
                phone: $contact['phone'],
                recipientType: $contact['type'],
                recipientId: $contact['id'],
                recipientName: $contact['name'],
                category: $message->category,
                event: $message->event,
                body: $this->sms->automaticText($subject, $body),
                dedupeKey: $message->dedupeKey,
                source: $message->source,
                user: $user,
                delivery: $delivery,
            ));
        } catch (SmsUnavailable $e) {
            $this->skip($delivery, $e->getMessage());

            return;
        }

        if ($queued === null) {
            $this->skip($delivery, 'This message was already sent to this number by SMS.');
        }
    }

    private function skip(NotificationDelivery $delivery, string $reason): void
    {
        $delivery->forceFill(['status' => DeliveryStatus::Skipped, 'error' => $reason])->save();
    }
}

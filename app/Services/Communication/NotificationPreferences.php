<?php

namespace App\Services\Communication;

use App\Enums\Communication\CommunicationChannel;
use App\Enums\Communication\MessageCategory;
use App\Models\Communication\NotificationPreference;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Configuration\SchoolConfigurationService;
use App\Services\Sms\SmsDispatcher;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Validation\ValidationException;

/**
 * Phase 12. Which channels a school message may use for one member, in three layers:
 *
 * 1. The school's notification settings (Settings → Notifications, Phase 8): whether in-app, email and SMS are used at
 *    all, the channels for parents, and whether attendance alerts and announcements are sent and through which
 *    channels. Attendance alerts also need attendance notifications switched on in the attendance settings.
 * 2. The member's own preferences per category and channel (no row: on).
 * 3. Mandatory channels: payment confirmations always reach the notification centre, whatever the member chose.
 *
 * SMS (Phase 13) is sent when the school can send SMS (a provider is set up and the subscription is active); before
 * that it can be chosen but is not sent.
 */
class NotificationPreferences
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly SchoolConfigurationService $configuration,
        private readonly AuditLogger $audit,
    ) {}

    /** @var array<string, array<string, mixed>> per school */
    private array $settings = [];

    /**
     * The channels a message of this category may use for the member.
     *
     * @param  string|null  $audience  'parent' for messages to a guardian, so the school's parent channels apply
     * @return array<int, CommunicationChannel>
     */
    public function channelsFor(User $user, MessageCategory $category, ?string $audience = null): array
    {
        $allowed = $this->schoolChannels($category, $audience);

        if ($allowed === []) {
            return [];
        }

        // The channel column is cast to CommunicationChannel; compare by value.
        $off = NotificationPreference::query()->where('user_id', $user->getKey())->where('category', $category->value)
            ->where('enabled', false)->get(['channel'])->map(fn (NotificationPreference $p) => $p->channel->value)->all();

        return array_values(array_filter($allowed, fn (CommunicationChannel $channel) => $category->isMandatory($channel)
            || ! in_array($channel->value, $off, true)));
    }

    /**
     * What the school's settings allow for a category (before the member's own choices).
     *
     * @return array<int, CommunicationChannel>
     */
    public function schoolChannels(MessageCategory $category, ?string $audience = null): array
    {
        $s = $this->notificationSettings();
        $channels = array_values(array_filter([
            $s['in_app_enabled'] ? CommunicationChannel::InApp : null,
            $s['email_enabled'] ? CommunicationChannel::Email : null,
            $s['sms_enabled'] ? CommunicationChannel::Sms : null,
        ]));

        $narrow = fn (array $names) => array_values(array_filter($channels, fn (CommunicationChannel $c) => in_array($c->value, (array) $names, true)));

        $channels = match ($category) {
            MessageCategory::Announcements => $s['announcements_enabled'] ? $narrow($s['announcement_channels']) : [],
            MessageCategory::Attendance => $s['attendance_alerts_enabled'] && $this->attendanceNotificationsOn() ? $narrow($s['attendance_alert_channels']) : [],
            default => $channels,
        };

        if ($audience === 'parent' && $category !== MessageCategory::Attendance) {
            $channels = array_values(array_filter($channels, fn (CommunicationChannel $c) => in_array($c->value, (array) $s['parent_channels'], true)));
        }

        // Mandatory in-app messages are kept even if the school narrowed its channels, as long as in-app is used at all.
        foreach ($category->mandatory() as $channel) {
            if ($channel === CommunicationChannel::InApp && $s['in_app_enabled'] && ! in_array($channel, $channels, true)) {
                $channels[] = $channel;
            }
        }

        return $channels;
    }

    /**
     * The member's preferences as shown on the preferences page: every category they may receive, each channel with
     * whether the school uses it, whether it is on, and whether it can be changed.
     *
     * @param  array<int, MessageCategory>  $categories
     * @return array<int, array<string, mixed>>
     */
    public function matrix(User $user, array $categories): array
    {
        $stored = NotificationPreference::query()->where('user_id', $user->getKey())->get()
            ->keyBy(fn (NotificationPreference $p) => $p->category->value.'.'.$p->channel->value);

        return array_map(function (MessageCategory $category) use ($stored) {
            $school = $this->schoolChannels($category);

            return [
                'category' => $category->value,
                'label' => $category->label(),
                'description' => $category->description(),
                'configurable' => $category->configurable(),
                'channels' => array_map(fn (CommunicationChannel $channel) => [
                    'channel' => $channel->value,
                    'label' => $channel->label(),
                    'schoolEnabled' => $category === MessageCategory::Account || in_array($channel, $school, true),
                    'enabled' => $category->isMandatory($channel) || (bool) ($stored[$category->value.'.'.$channel->value]?->enabled ?? true),
                    'mandatory' => $category->isMandatory($channel),
                    'available' => $channel !== CommunicationChannel::Sms || $this->smsAvailable(),
                ], CommunicationChannel::cases()),
            ];
        }, $categories);
    }

    private ?bool $smsAvailable = null;

    private function smsAvailable(): bool
    {
        return $this->smsAvailable ??= app(SmsDispatcher::class)->unavailableReason() === null;
    }

    /**
     * Saves the member's choices. Only configurable categories they may receive can be changed, and a mandatory channel
     * cannot be switched off.
     *
     * @param  array<int, MessageCategory>  $categories  the categories the member may receive
     * @param  array<string, array<string, mixed>>  $input  category => channel => bool
     */
    public function update(User $user, array $categories, array $input): void
    {
        $this->context->schoolOrFail();
        $allowed = array_map(fn (MessageCategory $c) => $c->value, array_filter($categories, fn (MessageCategory $c) => $c->configurable()));
        $changes = [];

        foreach ($input as $categoryValue => $channels) {
            $category = MessageCategory::tryFrom((string) $categoryValue);

            if ($category === null || ! in_array($category->value, $allowed, true) || ! is_array($channels)) {
                throw ValidationException::withMessages(['preferences' => 'You cannot change the preferences for '.((string) $categoryValue).'.']);
            }

            foreach ($channels as $channelValue => $enabled) {
                $channel = CommunicationChannel::tryFrom((string) $channelValue);

                if ($channel === null || ! is_bool($enabled)) {
                    throw ValidationException::withMessages(['preferences' => 'Choose on or off for each channel.']);
                }

                if (! $enabled && $category->isMandatory($channel)) {
                    throw ValidationException::withMessages(['preferences' => $category->label().' always reach you '.strtolower($channel->label()).'.']);
                }

                $changes[] = [$category, $channel, $enabled];
            }
        }

        $summary = [];

        foreach ($changes as [$category, $channel, $enabled]) {
            $row = NotificationPreference::query()->where('user_id', $user->getKey())->where('category', $category->value)
                ->where('channel', $channel->value)->first() ?? (new NotificationPreference)->forceFill([
                    'user_id' => $user->getKey(), 'category' => $category, 'channel' => $channel,
                ]);

            if ($row->exists && $row->enabled === $enabled) {
                continue;
            }

            $row->forceFill(['enabled' => $enabled])->save();
            $summary[$category->value.'.'.$channel->value] = $enabled;
        }

        if ($summary !== []) {
            $this->audit->record('communication.preferences_updated', $user, ['changes' => $summary], actor: $user);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function notificationSettings(): array
    {
        $id = $this->context->idOrFail();

        return $this->settings[$id] ??= $this->configuration->settings('notifications')['values'];
    }

    private function attendanceNotificationsOn(): bool
    {
        return (bool) ($this->configuration->settings('attendance')['values']['notifications_enabled'] ?? false);
    }
}

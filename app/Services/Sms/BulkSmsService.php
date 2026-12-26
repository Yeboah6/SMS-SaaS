<?php

namespace App\Services\Sms;

use App\Enums\Communication\AnnouncementAudience;
use App\Enums\Communication\CommunicationChannel;
use App\Enums\Communication\MessageCategory;
use App\Enums\Permission;
use App\Enums\Sms\SmsBatchStatus;
use App\Enums\Sms\SmsRecipientType;
use App\Jobs\Sms\ProcessSmsBatch;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Communication\NotificationPreference;
use App\Models\Sms\SmsBatch;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Communication\AudienceResolver;
use App\Services\Communication\NotificationPreferences;
use App\Services\People\AuthorizesActions;
use App\Services\Subscriptions\SmsWalletService;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Phase 13. Bulk SMS (sms.send). The browser only chooses a category, audiences, classes or streams and writes the
 * text; everything else is worked out here from the school's records:
 *
 * 1. preview(): recipients (AudienceResolver::contacts, one text per number, members who switched SMS off for the
 *    category left out), segments, credits, the wallet balance, and a token that fixes exactly what was previewed.
 * 2. confirm(): previews again and refuses if anything changed (recipients, text, cost) or credits are short, then
 *    creates the batch and queues it (ProcessSmsBatch). One bulk send at a time per school.
 *
 * Limits come from the platform SMS policy (longest message, most recipients). The school's notification settings must
 * have SMS switched on. Audited.
 */
class BulkSmsService
{
    use AuthorizesActions;

    /** The categories a bulk text can be sent as (payments and account messages are automatic only). */
    public const CATEGORIES = ['announcements', 'academic', 'attendance', 'fees'];

    public function __construct(
        private readonly SchoolContext $context,
        private readonly AudienceResolver $audiences,
        private readonly SmsDispatcher $dispatcher,
        private readonly SmsWalletService $wallet,
        private readonly SmsSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function preview(User $actor, array $input): array
    {
        $this->authorize($actor, Permission::SmsSend, 'You do not have permission to send bulk SMS.');
        $data = $this->validate($input);
        $school = $this->context->schoolOrFail();
        $resolved = $this->recipients($data);
        $measure = $this->dispatcher->measure($data['body']);
        $count = count($resolved['contacts']);
        $total = $count * $measure['credits'];
        $balance = $this->wallet->breakdown($school);
        $byType = array_count_values(array_column($resolved['contacts'], 'type'));

        return [
            'recipients' => $count,
            'byType' => ['guardian' => $byType['guardian'] ?? 0, 'staff' => $byType['staff'] ?? 0, 'student' => $byType['student'] ?? 0],
            'withoutNumber' => $resolved['invalid'],
            'optedOut' => $resolved['optedOut'],
            'sample' => array_map(fn (array $c) => ['name' => $c['name'], 'type' => SmsRecipientType::from($c['type'])->label(), 'phone' => self::mask($c['phone'])], array_slice(array_values($resolved['contacts']), 0, 8)),
            'encoding' => $measure['encoding']->label(),
            'characters' => $measure['characters'],
            'segments' => $measure['segments'],
            'creditsPerMessage' => $measure['credits'],
            'totalCredits' => $total,
            'balance' => $balance['balance'],
            'includedRemaining' => $balance['includedRemaining'],
            'purchasedRemaining' => $balance['purchasedRemaining'],
            'enoughCredits' => $total <= $balance['balance'],
            'maxRecipients' => (int) $this->settings->get('bulk_max_recipients'),
            'unavailable' => $this->dispatcher->unavailableReason($school),
            'problems' => $this->problems($count, $measure['segments'], $total, $balance['balance']),
            'token' => $this->token($data, $resolved['contacts'], $measure['credits']),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function confirm(User $actor, array $input, string $token): SmsBatch
    {
        $this->authorize($actor, Permission::SmsSend, 'You do not have permission to send bulk SMS.');
        $data = $this->validate($input);
        $school = $this->context->schoolOrFail();

        if (($reason = $this->dispatcher->unavailableReason($school)) !== null) {
            throw ValidationException::withMessages(['body' => $reason]);
        }

        $batch = DB::transaction(function () use ($actor, $data, $token, $school) {
            // One bulk send at a time: two confirmations of the same school wait for each other on the school row.
            DB::table('schools')->where('id', $school->getKey())->lockForUpdate()->first(['id']);

            if (SmsBatch::query()->whereIn('status', [SmsBatchStatus::Queued->value, SmsBatchStatus::Sending->value])->exists()) {
                throw ValidationException::withMessages(['body' => 'Another bulk SMS of this school is still being sent. Wait until it has finished.']);
            }

            $resolved = $this->recipients($data);
            $measure = $this->dispatcher->measure($data['body']);
            $count = count($resolved['contacts']);
            $total = $count * $measure['credits'];

            if (! hash_equals($this->token($data, $resolved['contacts'], $measure['credits']), $token)) {
                throw ValidationException::withMessages(['token' => 'The recipients, the message or its cost changed since the preview. Preview it again.']);
            }

            if (($problems = $this->problems($count, $measure['segments'], $total, $this->wallet->balance($school))) !== []) {
                throw ValidationException::withMessages(['body' => $problems[0]]);
            }

            $batch = (new SmsBatch)->forceFill([
                'school_id' => $school->getKey(),
                'category' => MessageCategory::from($data['category']),
                'title' => $data['title'],
                'body' => $data['body'],
                'audiences' => $data['audiences'],
                'targets' => $data['targets'],
                'status' => SmsBatchStatus::Queued,
                'encoding' => $measure['encoding'],
                'segments' => $measure['segments'],
                'recipient_count' => $count,
                'estimated_credits' => $total,
                'created_by' => $actor->getKey(),
                'confirmed_at' => now(),
            ]);
            $batch->save();

            ProcessSmsBatch::dispatch($batch->getKey());

            return $batch;
        });

        $this->audit->record('sms.bulk_confirmed', $batch, [
            'title' => $batch->title, 'category' => $batch->category->value, 'audiences' => $batch->audiences, 'targets' => count($batch->targets ?? []),
            'recipients' => $batch->recipient_count, 'segments' => $batch->segments, 'estimated_credits' => $batch->estimated_credits,
        ], actor: $actor);

        return $batch;
    }

    /**
     * The contacts of a batch, as at preview: audience contacts minus members who switched SMS off for the category.
     *
     * @param  array{category: string, audiences: array<int, string>, targets: array<int, array{class: int, stream: int|null}>}  $data
     * @return array{contacts: array<string, array{phone: string, type: string, id: int, name: string, user_id: int|null}>, invalid: int, optedOut: int}
     */
    public function recipients(array $data): array
    {
        $category = MessageCategory::from($data['category']);
        $resolved = $this->audiences->contacts(
            array_map(fn (string $a) => AnnouncementAudience::from($a), $data['audiences']),
            $data['targets'],
            $category === MessageCategory::Fees ? 'receives_financial' : 'receives_academic',
        );

        $userIds = array_values(array_filter(array_column($resolved['contacts'], 'user_id')));
        $off = $userIds === [] || $category->isMandatory(CommunicationChannel::Sms) ? [] : array_flip(NotificationPreference::query()->whereIn('user_id', $userIds)
            ->where('category', $category->value)->where('channel', CommunicationChannel::Sms->value)->where('enabled', false)->pluck('user_id')->map(fn ($id) => (int) $id)->all());
        $contacts = array_filter($resolved['contacts'], fn (array $c) => $c['user_id'] === null || ! isset($off[$c['user_id']]));

        return ['contacts' => $contacts, 'invalid' => $resolved['invalid'], 'optedOut' => count($resolved['contacts']) - count($contacts)];
    }

    /**
     * @return array<int, string>
     */
    private function problems(int $count, int $segments, int $total, int $balance): array
    {
        $problems = [];

        // The school's own switch (Settings, notifications): no SMS at all while it is off. Resolved here, not in the
        // constructor: NotificationPreferences keeps the settings it read, and this service may outlive a request.
        if (! in_array(CommunicationChannel::Sms, app(NotificationPreferences::class)->schoolChannels(MessageCategory::Academic), true)) {
            $problems[] = 'SMS is switched off in the school\'s notification settings.';
        }

        if ($count === 0) {
            $problems[] = 'Nobody in this audience has a usable mobile number.';
        }

        if ($count > (int) $this->settings->get('bulk_max_recipients')) {
            $problems[] = 'A bulk SMS can go to at most '.$this->settings->get('bulk_max_recipients').' numbers. Narrow the audience.';
        }

        if ($segments > (int) $this->settings->get('bulk_max_segments')) {
            $problems[] = 'The message is too long: at most '.$this->settings->get('bulk_max_segments').' SMS segments.';
        }

        if ($total > $balance) {
            $problems[] = "Not enough SMS credits: this send needs {$total} and the school has {$balance}.";
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, array<string, mixed>>  $contacts
     */
    private function token(array $data, array $contacts, int $credits): string
    {
        $numbers = array_keys($contacts);
        sort($numbers);

        return hash_hmac('sha256', json_encode([
            $this->context->idOrFail(), $data['category'], $data['title'], $data['body'], $data['audiences'], $data['targets'], $numbers, $credits,
        ]), (string) config('app.key'));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{category: string, title: string, body: string, audiences: array<int, string>, targets: array<int, array{class: int, stream: int|null}>}
     */
    private function validate(array $input): array
    {
        $data = Validator::make($input, [
            'category' => ['required', Rule::in(self::CATEGORIES)],
            'title' => ['required', 'string', 'max:150'],
            'body' => ['required', 'string', 'max:1600'],
            'audiences' => ['required', 'array', 'min:1'],
            'audiences.*' => ['string', Rule::in(AnnouncementAudience::values())],
            'targets' => ['nullable', 'array', 'max:50'],
            'targets.*.class_id' => ['required', 'integer'],
            'targets.*.stream_id' => ['nullable', 'integer'],
        ])->validate();

        // Classes and streams must be found in this school (the school scope); as for announcements (Phase 12).
        $targets = [];

        foreach ($data['targets'] ?? [] as $i => $t) {
            $class = SchoolClass::query()->whereKey((int) $t['class_id'])->first(['id', 'name']);
            $streamId = isset($t['stream_id']) && $t['stream_id'] !== '' ? (int) $t['stream_id'] : null;

            if ($class === null) {
                throw ValidationException::withMessages(["targets.{$i}.class_id" => 'Choose a class of this school.']);
            }

            if ($streamId !== null && ! ClassStream::query()->whereKey($streamId)->where('school_class_id', $class->getKey())->exists()) {
                throw ValidationException::withMessages(["targets.{$i}.stream_id" => "Choose a stream of {$class->name}."]);
            }

            $targets[$class->getKey().'-'.($streamId ?? 0)] = ['class' => (int) $class->getKey(), 'stream' => $streamId];
        }

        $audiences = array_values(array_unique($data['audiences']));
        sort($audiences);

        return [
            'category' => $data['category'],
            'title' => trim($data['title']),
            'body' => trim(str_replace("\r\n", "\n", $data['body'])),
            'audiences' => $audiences,
            'targets' => array_values($targets),
        ];
    }

    public static function mask(string $phone): string
    {
        return strlen($phone) > 7 ? substr($phone, 0, 4).str_repeat('•', strlen($phone) - 7).substr($phone, -3) : $phone;
    }
}

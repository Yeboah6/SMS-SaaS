<?php

namespace App\Services\Communication;

use App\Enums\Communication\AnnouncementAudience;
use App\Enums\Communication\AnnouncementCategory;
use App\Enums\Communication\AnnouncementStatus;
use App\Enums\Permission;
use App\Jobs\Communication\DeliverAnnouncement;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Communication\Announcement;
use App\Models\Communication\AnnouncementRecipient;
use App\Models\Communication\AnnouncementTarget;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
use App\Services\Tenancy\SchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Phase 12. School announcements. Drafts are written and edited with announcements.manage; publishing, scheduling and
 * archiving need announcements.publish. Publishing resolves the audience on the server (AudienceResolver) and fixes the
 * recipients in announcement_recipients, in one transaction with the announcement row locked, so an announcement is
 * published once and only its recipients ever see it. In-app and email notifications are then sent by a queued job
 * (DeliverAnnouncement) according to the school's settings and each recipient's preferences. Every change is audited.
 */
class AnnouncementService
{
    use AuthorizesActions;

    public function __construct(
        private readonly AudienceResolver $audiences,
        private readonly AuditLogger $audit,
        private readonly SchoolContext $context,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'title' => ['required', 'string', 'min:3', 'max:160'],
            'body' => ['required', 'string', 'max:5000'],
            'category' => ['required', Rule::in(AnnouncementCategory::values())],
            'is_important' => ['boolean'],
            'send_email' => ['boolean'],
            'audiences' => ['required', 'array', 'min:1'],
            'audiences.*' => ['string', 'distinct', Rule::in(AnnouncementAudience::values())],
            'targets' => ['nullable', 'array', 'max:50'],
            'targets.*.class_id' => ['required', 'integer'],
            'targets.*.stream_id' => ['nullable', 'integer'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data): Announcement
    {
        $this->authorize($actor, Permission::AnnouncementsManage, 'You do not have permission to write announcements.');
        [$fields, $targets] = $this->prepare($data);

        return DB::transaction(function () use ($actor, $fields, $targets) {
            $announcement = (new Announcement)->forceFill($fields + [
                'status' => AnnouncementStatus::Draft, 'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
            ]);
            $announcement->save();
            $this->syncTargets($announcement, $targets);
            $this->audit->record('announcement.created', $announcement, $this->summary($announcement, $targets), actor: $actor);

            return $announcement;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, Announcement $announcement, array $data): Announcement
    {
        $this->authorize($actor, Permission::AnnouncementsManage, 'You do not have permission to edit announcements.');
        [$fields, $targets] = $this->prepare($data);

        return DB::transaction(function () use ($actor, $announcement, $fields, $targets) {
            $announcement = $this->lock($announcement);

            if (! $announcement->status->editable()) {
                throw ValidationException::withMessages(['title' => 'A published or archived announcement cannot be edited.']);
            }

            $announcement->forceFill($fields + ['updated_by' => $actor->getKey()]);
            $changed = array_keys($announcement->getDirty());
            $announcement->save();
            $this->syncTargets($announcement, $targets);
            $this->audit->record('announcement.updated', $announcement, ['changed' => $changed] + $this->summary($announcement, $targets), actor: $actor);

            return $announcement;
        });
    }

    /**
     * Publishes now. $actor null is the scheduler publishing a scheduled announcement on behalf of whoever scheduled it.
     */
    public function publish(?User $actor, Announcement $announcement): Announcement
    {
        if ($actor !== null) {
            $this->authorize($actor, Permission::AnnouncementsPublish, 'You do not have permission to publish announcements.');
        }

        $published = DB::transaction(function () use ($actor, $announcement) {
            $announcement = $this->lock($announcement);

            if (! $announcement->status->editable()) {
                throw ValidationException::withMessages(['status' => 'This announcement has already been published or archived.']);
            }

            $recipients = $this->audiences->resolve($announcement->audienceList(), $this->targetsOf($announcement));

            if ($recipients === []) {
                throw ValidationException::withMessages(['audiences' => 'Nobody would receive this announcement: no active member matches the chosen audience.']);
            }

            $now = now();
            $schoolId = $this->context->idOrFail();

            foreach (array_chunk($recipients, 500, true) as $chunk) {
                $rows = [];

                foreach ($chunk as $userId => $reason) {
                    $rows[] = ['school_id' => $schoolId, 'announcement_id' => $announcement->getKey(), 'user_id' => $userId, 'audience' => $reason, 'created_at' => $now];
                }

                AnnouncementRecipient::query()->insertOrIgnore($rows);
            }

            $publisher = $actor?->getKey() ?? $announcement->updated_by;
            $announcement->forceFill([
                'status' => AnnouncementStatus::Published,
                'published_at' => $now,
                'published_by' => $publisher,
                'publish_at' => $announcement->publish_at ?? $now,
                'recipient_count' => count($recipients),
            ])->save();

            $this->audit->record('announcement.published', $announcement, [
                'recipients' => count($recipients),
                'by_audience' => array_count_values($recipients),
                'scheduled' => $actor === null,
            ], actor: $actor ?? User::query()->find($publisher));

            return $announcement;
        });

        DeliverAnnouncement::dispatch($published->getKey());

        return $published;
    }

    public function schedule(User $actor, Announcement $announcement, string $publishAt): Announcement
    {
        $this->authorize($actor, Permission::AnnouncementsPublish, 'You do not have permission to schedule announcements.');
        $at = CarbonImmutable::parse($publishAt);

        if ($at->lessThanOrEqualTo(now()->addMinute())) {
            throw ValidationException::withMessages(['publish_at' => 'Choose a time in the future, or publish now.']);
        }

        return DB::transaction(function () use ($actor, $announcement, $at) {
            $announcement = $this->lock($announcement);

            if (! $announcement->status->editable()) {
                throw ValidationException::withMessages(['publish_at' => 'Only a draft or scheduled announcement can be scheduled.']);
            }

            if ($this->audiences->resolve($announcement->audienceList(), $this->targetsOf($announcement)) === []) {
                throw ValidationException::withMessages(['audiences' => 'Nobody would receive this announcement: no active member matches the chosen audience.']);
            }

            $announcement->forceFill(['status' => AnnouncementStatus::Scheduled, 'publish_at' => $at, 'updated_by' => $actor->getKey()])->save();
            $this->audit->record('announcement.scheduled', $announcement, ['publish_at' => $at->toIso8601String()], actor: $actor);

            return $announcement;
        });
    }

    public function unschedule(User $actor, Announcement $announcement): Announcement
    {
        $this->authorize($actor, Permission::AnnouncementsPublish, 'You do not have permission to change the schedule.');

        return DB::transaction(function () use ($actor, $announcement) {
            $announcement = $this->lock($announcement);

            if ($announcement->status !== AnnouncementStatus::Scheduled) {
                throw ValidationException::withMessages(['publish_at' => 'This announcement is not scheduled.']);
            }

            $announcement->forceFill(['status' => AnnouncementStatus::Draft, 'publish_at' => null, 'updated_by' => $actor->getKey()])->save();
            $this->audit->record('announcement.unscheduled', $announcement, [], actor: $actor);

            return $announcement;
        });
    }

    public function archive(User $actor, Announcement $announcement): Announcement
    {
        $this->authorize($actor, Permission::AnnouncementsPublish, 'You do not have permission to archive announcements.');

        return DB::transaction(function () use ($actor, $announcement) {
            $announcement = $this->lock($announcement);

            if ($announcement->status !== AnnouncementStatus::Published) {
                throw ValidationException::withMessages(['status' => 'Only a published announcement can be archived. Delete a draft instead.']);
            }

            $announcement->forceFill(['status' => AnnouncementStatus::Archived, 'archived_at' => now(), 'archived_by' => $actor->getKey()])->save();
            $this->audit->record('announcement.archived', $announcement, ['recipients' => $announcement->recipient_count], actor: $actor);

            return $announcement;
        });
    }

    public function delete(User $actor, Announcement $announcement): void
    {
        $this->authorize($actor, Permission::AnnouncementsManage, 'You do not have permission to delete announcements.');

        DB::transaction(function () use ($actor, $announcement) {
            $announcement = $this->lock($announcement);

            if ($announcement->status !== AnnouncementStatus::Draft) {
                throw ValidationException::withMessages(['status' => 'Only a draft can be deleted. Archive a published announcement instead.']);
            }

            $this->audit->record('announcement.deleted', $announcement, ['title' => $announcement->title], actor: $actor);
            $announcement->targets()->delete();
            $announcement->delete();
        });
    }

    /**
     * Recipient counts for the audience as it stands, before publishing.
     *
     * @return array<string, int>
     */
    public function preview(Announcement $announcement): array
    {
        return $this->audiences->preview($announcement->audienceList(), $this->targetsOf($announcement));
    }

    /**
     * Publishes every scheduled announcement of the current school whose time has come. The person who scheduled it
     * must still be allowed to publish; otherwise it goes back to draft (audited) instead of being sent.
     */
    public function publishDue(): int
    {
        $count = 0;

        foreach (Announcement::query()->where('status', AnnouncementStatus::Scheduled->value)->where('publish_at', '<=', now())->orderBy('publish_at')->get() as $announcement) {
            $scheduler = $announcement->updated_by ? User::query()->find($announcement->updated_by) : null;

            if ($scheduler === null || ! $scheduler->isActive() || ! $scheduler->checkPermissionTo(Permission::AnnouncementsPublish->value)) {
                $announcement->forceFill(['status' => AnnouncementStatus::Draft])->save();
                $this->audit->record('announcement.schedule_cancelled', $announcement, ['reason' => 'The person who scheduled it can no longer publish announcements.'], actor: $scheduler);

                continue;
            }

            try {
                $this->publish(null, $announcement);
                $count++;
            } catch (ValidationException $e) {
                $announcement->forceFill(['status' => AnnouncementStatus::Draft])->save();
                $this->audit->record('announcement.schedule_cancelled', $announcement, ['reason' => collect($e->errors())->flatten()->first()], actor: $scheduler);
            }
        }

        return $count;
    }

    /**
     * @return array<int, array{class: int, stream: int|null}>
     */
    public function targetsOf(Announcement $announcement): array
    {
        return AnnouncementTarget::query()->where('announcement_id', $announcement->getKey())->get(['school_class_id', 'class_stream_id'])
            ->map(fn (AnnouncementTarget $t) => ['class' => (int) $t->school_class_id, 'stream' => $t->class_stream_id ? (int) $t->class_stream_id : null])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: array<string, mixed>, 1: array<int, array{class: int, stream: int|null}>}
     */
    private function prepare(array $data): array
    {
        $audiences = array_values(array_unique(array_map('strval', (array) ($data['audiences'] ?? []))));

        if (in_array(AnnouncementAudience::Everyone->value, $audiences, true)) {
            $audiences = [AnnouncementAudience::Everyone->value];
        }

        $targets = [];

        foreach ((array) ($data['targets'] ?? []) as $i => $target) {
            $class = SchoolClass::query()->whereKey((int) ($target['class_id'] ?? 0))->first();

            if ($class === null) {
                throw ValidationException::withMessages(["targets.{$i}.class_id" => 'Choose a class of this school.']);
            }

            $streamId = isset($target['stream_id']) && $target['stream_id'] !== null && $target['stream_id'] !== '' ? (int) $target['stream_id'] : null;

            if ($streamId !== null && ! ClassStream::query()->whereKey($streamId)->where('school_class_id', $class->getKey())->exists()) {
                throw ValidationException::withMessages(["targets.{$i}.stream_id" => "Choose a stream of {$class->name}."]);
            }

            $targets[$class->getKey().'-'.($streamId ?? 0)] = ['class' => (int) $class->getKey(), 'stream' => $streamId];
        }

        $narrowable = array_intersect($audiences, [AnnouncementAudience::Teachers->value, AnnouncementAudience::Parents->value, AnnouncementAudience::Students->value]);

        if ($targets !== [] && $narrowable === []) {
            throw ValidationException::withMessages(['targets' => 'Classes can narrow teachers, parents or students only. Choose one of them, or remove the classes.']);
        }

        return [[
            'title' => trim((string) $data['title']),
            'body' => trim(str_replace("\r\n", "\n", (string) $data['body'])),
            'category' => AnnouncementCategory::from((string) $data['category']),
            'is_important' => (bool) ($data['is_important'] ?? false),
            'send_email' => (bool) ($data['send_email'] ?? false),
            'audiences' => $audiences,
        ], array_values($targets)];
    }

    /**
     * @param  array<int, array{class: int, stream: int|null}>  $targets
     */
    private function syncTargets(Announcement $announcement, array $targets): void
    {
        AnnouncementTarget::query()->where('announcement_id', $announcement->getKey())->delete();

        foreach ($targets as $target) {
            (new AnnouncementTarget)->forceFill([
                'announcement_id' => $announcement->getKey(), 'school_class_id' => $target['class'], 'class_stream_id' => $target['stream'],
            ])->save();
        }
    }

    private function lock(Announcement $announcement): Announcement
    {
        return Announcement::query()->whereKey($announcement->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  array<int, array{class: int, stream: int|null}>  $targets
     * @return array<string, mixed>
     */
    private function summary(Announcement $announcement, array $targets): array
    {
        return [
            'title' => $announcement->title,
            'category' => $announcement->category->value,
            'audiences' => $announcement->audiences,
            'classes' => count($targets),
            'send_email' => $announcement->send_email,
        ];
    }
}

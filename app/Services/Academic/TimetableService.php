<?php

namespace App\Services\Academic;

use App\Enums\AcademicStatus;
use App\Enums\People\EmploymentStatus;
use App\Enums\People\RecordStatus;
use App\Enums\Permission;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Academic\Subject;
use App\Models\Academic\TeachingAssignment;
use App\Models\Academic\TimetableEntry;
use App\Models\Academic\TimetablePeriod;
use App\Models\Academic\TimetableRoom;
use App\Models\People\StaffMember;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The school timetable: periods (time slots, breaks included), rooms, and lessons per term. A lesson is a class (or
 * stream), subject, teacher and room in one slot (a school day and a period). Before anything is saved the service
 * reports every conflict in words: the class, a stream of it, the teacher or the room already busy in that slot. The
 * database unique keys back this up under concurrent saves, and each save locks the term row.
 */
class TimetableService
{
    use AuthorizesActions;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly AcademicPolicy $policy,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function periodRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:50'],
            'starts_at' => ['required', 'date_format:H:i'],
            'ends_at' => ['required', 'date_format:H:i', 'after:starts_at'],
            'is_break' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function roomRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60'],
            'code' => ['nullable', 'string', 'max:20'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:5000'],
            'status' => ['sometimes', Rule::in([RecordStatus::Active->value, RecordStatus::Inactive->value])],
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function entryRules(): array
    {
        return [
            'academic_term_id' => ['required', 'integer'],
            'weekday' => ['required', 'integer', 'between:1,7'],
            'timetable_period_id' => ['required', 'integer'],
            'school_class_id' => ['required', 'integer'],
            'class_stream_id' => ['nullable', 'integer'],
            'subject_id' => ['required', 'integer'],
            'staff_member_id' => ['nullable', 'integer'],
            'timetable_room_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data  validated with periodRules()
     */
    public function savePeriod(User $actor, ?TimetablePeriod $period, array $data): TimetablePeriod
    {
        $this->authorize($actor, Permission::TimetableManage, 'You do not have permission to manage the timetable.');
        $this->context->schoolOrFail();
        $isBreak = (bool) ($data['is_break'] ?? false);

        $saved = DB::transaction(function () use ($period, $data, $isBreak) {
            $all = TimetablePeriod::query()->lockForUpdate()->get();
            $others = $all->when($period !== null, fn ($c) => $c->reject(fn ($p) => (int) $p->getKey() === (int) $period->getKey()));

            if ($others->contains(fn ($p) => mb_strtolower($p->name) === mb_strtolower(trim($data['name'])))) {
                throw ValidationException::withMessages(['name' => 'Another period already has this name.']);
            }

            $overlap = $others->first(fn ($p) => $p->startTime() < $data['ends_at'] && $data['starts_at'] < $p->endTime());

            if ($overlap !== null) {
                throw ValidationException::withMessages(['starts_at' => "This overlaps {$overlap->name} ({$overlap->startTime()} to {$overlap->endTime()})."]);
            }

            if ($period !== null && $isBreak && ! $period->is_break && TimetableEntry::query()->where('timetable_period_id', $period->getKey())->exists()) {
                throw ValidationException::withMessages(['is_break' => 'Lessons are scheduled in this period. Move them before making it a break.']);
            }

            $period ??= new TimetablePeriod;
            $period->forceFill([
                'name' => trim($data['name']),
                'starts_at' => $data['starts_at'],
                'ends_at' => $data['ends_at'],
                'is_break' => $isBreak,
                'sort_order' => $period->exists ? $period->sort_order : 1000 + $all->count() + 1,
            ])->save();

            $this->resequence();

            return $period;
        });

        $this->audit->record('timetable.period_saved', $saved, ['name' => $saved->name, 'from' => $data['starts_at'], 'to' => $data['ends_at'], 'break' => $isBreak], actor: $actor);

        return $saved->refresh();
    }

    public function deletePeriod(User $actor, TimetablePeriod $period): void
    {
        $this->authorize($actor, Permission::TimetableManage, 'You do not have permission to manage the timetable.');

        DB::transaction(function () use ($period) {
            TimetablePeriod::query()->lockForUpdate()->get();

            if (TimetableEntry::query()->where('timetable_period_id', $period->getKey())->exists()) {
                throw ValidationException::withMessages(['period' => "Lessons are scheduled in {$period->name}. Remove them first."]);
            }

            $period->delete();
            $this->resequence();
        });

        $this->audit->record('timetable.period_deleted', null, ['name' => $period->name], actor: $actor);
    }

    /**
     * @param  array<string, mixed>  $data  validated with roomRules()
     */
    public function saveRoom(User $actor, ?TimetableRoom $room, array $data): TimetableRoom
    {
        $this->authorize($actor, Permission::TimetableManage, 'You do not have permission to manage the timetable.');
        $this->context->schoolOrFail();

        $taken = TimetableRoom::query()->where('name', trim($data['name']))
            ->when($room !== null, fn ($q) => $q->whereKeyNot($room->getKey()))->exists();

        if ($taken) {
            throw ValidationException::withMessages(['name' => 'Another room already has this name.']);
        }

        $room ??= new TimetableRoom;
        $room->forceFill([
            'name' => trim($data['name']),
            'code' => isset($data['code']) && trim((string) $data['code']) !== '' ? trim((string) $data['code']) : null,
            'capacity' => $data['capacity'] ?? null,
            'status' => $data['status'] ?? ($room->exists ? $room->status->value : RecordStatus::Active->value),
        ]);

        try {
            $room->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'Another room already has this name.']);
        }

        $this->audit->record('timetable.room_saved', $room, ['name' => $room->name], actor: $actor);

        return $room;
    }

    public function deleteRoom(User $actor, TimetableRoom $room): void
    {
        $this->authorize($actor, Permission::TimetableManage, 'You do not have permission to manage the timetable.');

        if (TimetableEntry::query()->where('timetable_room_id', $room->getKey())->exists()) {
            throw ValidationException::withMessages(['room' => "{$room->name} is used by lessons. Make it inactive instead."]);
        }

        $room->delete();
        $this->audit->record('timetable.room_deleted', null, ['name' => $room->name], actor: $actor);
    }

    /**
     * Problems that would stop the lesson being saved (errors, keyed by field) and things worth knowing (warnings).
     *
     * @param  array<string, mixed>  $data  validated with entryRules()
     * @return array{errors: array<string, string>, warnings: array<int, string>}
     */
    public function check(array $data, ?TimetableEntry $ignore = null): array
    {
        $errors = [];
        $warnings = [];

        $term = AcademicTerm::query()->find($data['academic_term_id']);
        $period = TimetablePeriod::query()->find($data['timetable_period_id']);
        $class = SchoolClass::query()->find($data['school_class_id']);
        $stream = empty($data['class_stream_id']) ? null : ClassStream::query()->find($data['class_stream_id']);
        $subject = Subject::query()->find($data['subject_id']);
        $teacher = empty($data['staff_member_id']) ? null : StaffMember::query()->find($data['staff_member_id']);
        $room = empty($data['timetable_room_id']) ? null : TimetableRoom::query()->find($data['timetable_room_id']);
        $weekday = (int) $data['weekday'];

        if ($term === null || $term->status === AcademicStatus::Closed) {
            $errors['academic_term_id'] = 'Choose a term that is not closed.';
        }

        if (! in_array($weekday, $this->policy->schoolDays(), true)) {
            $errors['weekday'] = $this->dayName($weekday).' is not a school day. School days are set in Settings → Attendance.';
        }

        if ($period === null) {
            $errors['timetable_period_id'] = 'Choose a period.';
        } elseif ($period->is_break) {
            $errors['timetable_period_id'] = "{$period->name} is a break.";
        }

        if ($class === null || ($class->status !== RecordStatus::Active && (int) $ignore?->school_class_id !== (int) $class->getKey())) {
            $errors['school_class_id'] = 'Choose an active class.';
        } elseif (! empty($data['class_stream_id']) && ($stream === null || (int) $stream->school_class_id !== (int) $class->getKey())) {
            $errors['class_stream_id'] = "Choose a stream of {$class->name}.";
        }

        if ($subject === null) {
            $errors['subject_id'] = 'Choose a subject.';
        } elseif ($class !== null && ! DB::table('class_subject')->where('school_id', $this->context->idOrFail())->where('school_class_id', $class->getKey())->where('subject_id', $subject->getKey())->exists()) {
            $errors['subject_id'] = "{$subject->name} is not taught in {$class->name}.";
        }

        if (! empty($data['staff_member_id']) && ($teacher === null || ! $teacher->isTeacher()
            || ($teacher->employment_status !== EmploymentStatus::Active && (int) $ignore?->staff_member_id !== (int) $teacher->getKey()))) {
            $errors['staff_member_id'] = 'Choose an active teacher.';
            $teacher = null;
        }

        if (! empty($data['timetable_room_id']) && ($room === null || ($room->status !== RecordStatus::Active && (int) $ignore?->timetable_room_id !== (int) $room->getKey()))) {
            $errors['timetable_room_id'] = 'Choose an active room.';
            $room = null;
        }

        if ($term === null || $period === null || $class === null) {
            return ['errors' => $errors, 'warnings' => $warnings];
        }

        $slot = TimetableEntry::query()->where('academic_term_id', $term->getKey())->where('weekday', $weekday)
            ->where('timetable_period_id', $period->getKey())
            ->when($ignore !== null, fn ($q) => $q->whereKeyNot($ignore->getKey()))
            ->with(['schoolClass:id,name', 'stream:id,name', 'subject:id,name', 'teacher:id,first_name,middle_name,last_name', 'room:id,name'])
            ->get();
        $when = $this->dayName($weekday).', '.$period->name;
        $streamId = $stream?->getKey();

        $classClash = $slot->first(fn (TimetableEntry $e) => (int) $e->school_class_id === (int) $class->getKey()
            && ($e->class_stream_id === null || $streamId === null || (int) $e->class_stream_id === (int) $streamId));

        if ($classClash !== null) {
            $errors['school_class_id'] ??= trim($class->name.' '.($classClash->stream?->name ?? ''))." already has {$classClash->subject?->name} on {$when}.";
        }

        if ($teacher !== null) {
            $teacherClash = $slot->first(fn (TimetableEntry $e) => (int) $e->staff_member_id === (int) $teacher->getKey());

            if ($teacherClash !== null) {
                $errors['staff_member_id'] = "{$teacher->full_name} already teaches ".trim($teacherClash->schoolClass?->name.' '.($teacherClash->stream?->name ?? ''))." ({$teacherClash->subject?->name}) on {$when}.";
            } elseif ($subject !== null) {
                $assigned = TeachingAssignment::query()->open()->where('staff_member_id', $teacher->getKey())->where('school_class_id', $class->getKey())
                    ->where(fn ($q) => $q->whereNull('subject_id')->orWhere('subject_id', $subject->getKey()))
                    ->where(fn ($q) => $q->whereNull('class_stream_id')->when($streamId !== null, fn ($q) => $q->orWhere('class_stream_id', $streamId)))
                    ->exists();

                if (! $assigned) {
                    $warnings[] = "{$teacher->full_name} has no teaching assignment for {$subject->name} in {$class->name}.";
                }
            }
        }

        if ($room !== null) {
            $roomClash = $slot->first(fn (TimetableEntry $e) => (int) $e->timetable_room_id === (int) $room->getKey());

            if ($roomClash !== null) {
                $errors['timetable_room_id'] = "{$room->name} is used by ".trim($roomClash->schoolClass?->name.' '.($roomClash->stream?->name ?? ''))." ({$roomClash->subject?->name}) on {$when}.";
            }
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * @param  array<string, mixed>  $data  validated with entryRules()
     */
    public function saveEntry(User $actor, ?TimetableEntry $entry, array $data): TimetableEntry
    {
        $this->authorize($actor, Permission::TimetableManage, 'You do not have permission to manage the timetable.');
        $this->context->schoolOrFail();

        $saved = DB::transaction(function () use ($actor, $entry, $data) {
            AcademicTerm::query()->whereKey($data['academic_term_id'])->lockForUpdate()->first();

            if ($entry !== null && (int) $entry->academic_term_id !== (int) $data['academic_term_id']) {
                throw ValidationException::withMessages(['academic_term_id' => 'A lesson cannot move to another term.']);
            }

            $result = $this->check($data, $entry);

            if ($result['errors'] !== []) {
                throw ValidationException::withMessages($result['errors']);
            }

            $entry ??= (new TimetableEntry)->forceFill(['created_by' => $actor->getKey()]);
            $entry->forceFill([
                'academic_term_id' => $data['academic_term_id'],
                'weekday' => (int) $data['weekday'],
                'timetable_period_id' => $data['timetable_period_id'],
                'school_class_id' => $data['school_class_id'],
                'class_stream_id' => $data['class_stream_id'] ?? null,
                'subject_id' => $data['subject_id'],
                'staff_member_id' => $data['staff_member_id'] ?? null,
                'timetable_room_id' => $data['timetable_room_id'] ?? null,
                'notes' => isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
                'updated_by' => $actor->getKey(),
            ]);

            try {
                $entry->save();
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['timetable_period_id' => 'Someone else has just used this slot. Refresh and try again.']);
            }

            return $entry;
        });

        $this->audit->record('timetable.lesson_saved', $saved, $this->describe($saved), actor: $actor);

        return $saved;
    }

    public function deleteEntry(User $actor, TimetableEntry $entry): void
    {
        $this->authorize($actor, Permission::TimetableManage, 'You do not have permission to manage the timetable.');
        $described = $this->describe($entry);
        $entry->delete();
        $this->audit->record('timetable.lesson_removed', null, $described, actor: $actor);
    }

    /**
     * Copies every lesson of one term into another term that has none yet. Lessons whose class, subject, teacher or
     * room is no longer active, or that fall on a day that is no longer a school day, are skipped.
     *
     * @return array{copied: int, skipped: int}
     */
    public function copyTerm(User $actor, AcademicTerm $from, AcademicTerm $to): array
    {
        $this->authorize($actor, Permission::TimetableManage, 'You do not have permission to manage the timetable.');

        if ((int) $from->getKey() === (int) $to->getKey()) {
            throw ValidationException::withMessages(['academic_term_id' => 'Choose a different term to copy from.']);
        }

        $result = DB::transaction(function () use ($actor, $from, $to) {
            AcademicTerm::query()->whereKey($to->getKey())->lockForUpdate()->first();

            if ($to->status === AcademicStatus::Closed) {
                throw ValidationException::withMessages(['academic_term_id' => "{$to->name} is closed."]);
            }

            if (TimetableEntry::query()->where('academic_term_id', $to->getKey())->exists()) {
                throw ValidationException::withMessages(['academic_term_id' => "{$to->name} already has lessons. Copying only fills an empty timetable."]);
            }

            $copied = 0;
            $skipped = 0;

            foreach (TimetableEntry::query()->where('academic_term_id', $from->getKey())->get() as $lesson) {
                $data = ['academic_term_id' => $to->getKey()] + $lesson->only(['weekday', 'timetable_period_id', 'school_class_id', 'class_stream_id', 'subject_id', 'staff_member_id', 'timetable_room_id', 'notes']);

                if ($this->check($data)['errors'] !== []) {
                    $skipped++;

                    continue;
                }

                (new TimetableEntry)->forceFill($data + ['created_by' => $actor->getKey(), 'updated_by' => $actor->getKey()])->save();
                $copied++;
            }

            return ['copied' => $copied, 'skipped' => $skipped];
        });

        $this->audit->record('timetable.term_copied', $to, ['from' => $from->name, 'to' => $to->name] + $result, actor: $actor);

        return $result;
    }

    /**
     * A timetable grid for one class (or stream), teacher or room in a term.
     *
     * @param  array{class?: int|null, stream?: int|null, teacher?: int|null, room?: int|null}  $filter
     * @return array{days: array<int, array{day: int, name: string}>, periods: Collection<int, TimetablePeriod>, lessons: Collection<int, TimetableEntry>}
     */
    public function grid(AcademicTerm $term, array $filter): array
    {
        $lessons = TimetableEntry::query()->where('academic_term_id', $term->getKey())
            ->when(! empty($filter['class']), fn ($q) => $q->where('school_class_id', $filter['class'])
                // A stream's timetable includes the whole-class lessons.
                ->when(! empty($filter['stream']), fn ($q) => $q->where(fn ($q) => $q->whereNull('class_stream_id')->orWhere('class_stream_id', $filter['stream']))))
            ->when(! empty($filter['teacher']), fn ($q) => $q->where('staff_member_id', $filter['teacher']))
            ->when(! empty($filter['room']), fn ($q) => $q->where('timetable_room_id', $filter['room']))
            ->with(['schoolClass:id,name', 'stream:id,name', 'subject:id,name,code', 'teacher:id,first_name,middle_name,last_name', 'room:id,name'])
            ->get();

        $days = collect($this->policy->schoolDays())->merge($lessons->pluck('weekday'))->unique()->sort()->values()
            ->map(fn ($day) => ['day' => (int) $day, 'name' => $this->dayName((int) $day)])->all();

        return ['days' => $days, 'periods' => TimetablePeriod::query()->orderBy('sort_order')->get(), 'lessons' => $lessons];
    }

    public function dayName(int $weekday): string
    {
        return ['', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'][$weekday] ?? 'Day '.$weekday;
    }

    /** Numbers periods 1..n by start time. Two passes avoid colliding with the unique sort order. */
    private function resequence(): void
    {
        $periods = TimetablePeriod::query()->orderBy('starts_at')->get();

        foreach ($periods as $i => $period) {
            $period->forceFill(['sort_order' => 2000 + $i])->save();
        }

        foreach ($periods as $i => $period) {
            $period->forceFill(['sort_order' => $i + 1])->save();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(TimetableEntry $entry): array
    {
        $entry->loadMissing(['schoolClass:id,name', 'stream:id,name', 'subject:id,name', 'period:id,name', 'teacher:id,first_name,middle_name,last_name', 'room:id,name']);

        return [
            'day' => $this->dayName((int) $entry->weekday),
            'period' => $entry->period?->name,
            'class' => trim(($entry->schoolClass?->name ?? '').' '.($entry->stream?->name ?? '')),
            'subject' => $entry->subject?->name,
            'teacher' => $entry->teacher?->full_name,
            'room' => $entry->room?->name,
        ];
    }
}

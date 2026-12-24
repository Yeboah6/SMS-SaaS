<?php

namespace App\Services\Academic;

use App\Enums\Permission;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Academic\TeachingAssignment;
use App\Models\People\StaffMember;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which classes, streams and subjects a user may work with. Holders of academics.all_classes reach every class of the
 * school. Anyone else reaches only what their own staff record teaches in the current school: classes and streams
 * they are class teacher of, and their open teaching assignments. A user without a staff record reaches nothing.
 *
 * Built from the current school's records only (all models are school-scoped), so it never carries over between
 * schools; build a new one per request rather than caching it.
 */
class TeacherScope
{
    /** @var array<int, array{class: int, stream: int|null, subject: int|null}>|null */
    private ?array $grants = null;

    private ?StaffMember $staff = null;

    private bool $staffLoaded = false;

    public function __construct(private readonly User $user) {}

    public static function for(User $user): self
    {
        return new self($user);
    }

    public function all(): bool
    {
        return $this->user->hasPermissionTo(Permission::AcademicsAllClasses->value);
    }

    /** The user's own staff record in the current school, if any. */
    public function staff(): ?StaffMember
    {
        if (! $this->staffLoaded) {
            $this->staff = StaffMember::query()->where('user_id', $this->user->getKey())->first();
            $this->staffLoaded = true;
        }

        return $this->staff;
    }

    /**
     * What the user teaches: one row per class (whole class: stream null), stream, and subject (null: every subject).
     *
     * @return array<int, array{class: int, stream: int|null, subject: int|null}>
     */
    public function grants(): array
    {
        if ($this->grants !== null) {
            return $this->grants;
        }

        $staff = $this->staff();

        if ($staff === null) {
            return $this->grants = [];
        }

        $grants = [];

        foreach (SchoolClass::query()->where('class_teacher_id', $staff->getKey())->pluck('id') as $class) {
            $grants[] = ['class' => (int) $class, 'stream' => null, 'subject' => null];
        }

        foreach (ClassStream::query()->where('class_teacher_id', $staff->getKey())->get(['id', 'school_class_id']) as $stream) {
            $grants[] = ['class' => (int) $stream->school_class_id, 'stream' => (int) $stream->getKey(), 'subject' => null];
        }

        foreach (TeachingAssignment::query()->open()->where('staff_member_id', $staff->getKey())->get(['school_class_id', 'class_stream_id', 'subject_id']) as $a) {
            $grants[] = ['class' => (int) $a->school_class_id, 'stream' => $a->class_stream_id ? (int) $a->class_stream_id : null, 'subject' => $a->subject_id ? (int) $a->subject_id : null];
        }

        return $this->grants = $grants;
    }

    /** True when the user is class teacher of the class (whole class) or of the given stream. */
    public function isClassTeacher(int $classId, ?int $streamId = null): bool
    {
        if ($this->all()) {
            return true;
        }

        $staff = $this->staff();

        if ($staff === null) {
            return false;
        }

        if (SchoolClass::query()->whereKey($classId)->where('class_teacher_id', $staff->getKey())->exists()) {
            return true;
        }

        return $streamId !== null && ClassStream::query()->whereKey($streamId)->where('class_teacher_id', $staff->getKey())->exists();
    }

    /**
     * Whether the user works with this class (and stream, and subject). A whole-class grant covers every stream; a grant
     * with no subject covers every subject. Asking about a whole class (stream null) needs a whole-class grant unless
     * $anyStream is set, which accepts a grant on any one of its streams (used for read access to class lists).
     */
    public function covers(int $classId, ?int $streamId = null, ?int $subjectId = null, bool $anyStream = false): bool
    {
        if ($this->all()) {
            return true;
        }

        foreach ($this->grants() as $grant) {
            if ($grant['class'] !== $classId) {
                continue;
            }

            $streamOk = $grant['stream'] === null || $grant['stream'] === $streamId || ($anyStream && $streamId === null);
            $subjectOk = $grant['subject'] === null || $subjectId === null || $grant['subject'] === $subjectId;

            if ($streamOk && $subjectOk) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the user's own open teaching assignments cover this class, stream and subject. Unlike covers(), being class
     * teacher alone is not enough: marks and subject remarks belong to the teachers who teach the subject.
     */
    public function teaches(int $classId, ?int $streamId, int $subjectId): bool
    {
        if ($this->all()) {
            return true;
        }

        $staff = $this->staff();

        if ($staff === null) {
            return false;
        }

        return TeachingAssignment::query()->open()
            ->where('staff_member_id', $staff->getKey())
            ->where('school_class_id', $classId)
            ->where(fn ($q) => $q->whereNull('class_stream_id')->when($streamId !== null, fn ($q) => $q->orWhere('class_stream_id', $streamId)))
            ->where(fn ($q) => $q->whereNull('subject_id')->orWhere('subject_id', $subjectId))
            ->exists();
    }

    /** Ids of the classes the user reaches at all (null: every class). */
    public function classIds(): ?array
    {
        return $this->all() ? null : array_values(array_unique(array_column($this->grants(), 'class')));
    }

    /** Restricts a query with a school_class_id column to the user's classes. */
    public function restrict(Builder $query, string $column = 'school_class_id'): Builder
    {
        $ids = $this->classIds();

        return $ids === null ? $query : $query->whereIn($column, $ids ?: [0]);
    }

    /**
     * Narrows rows that carry a class and a stream to those covers(class, stream, anyStream: true) accepts: every row of
     * a class taught as a whole, rows of the streams taught, and rows without a stream in a class with a taught stream.
     * Use it for lists of records that belong to a stream (registers, report cards), so other streams' rows stay hidden.
     */
    public function restrictStreams(Builder $query, string $classColumn = 'school_class_id', string $streamColumn = 'class_stream_id'): Builder
    {
        if ($this->all()) {
            return $query;
        }

        $grants = collect($this->grants());
        $wholeClasses = $grants->whereNull('stream')->pluck('class')->unique()->values()->all();
        $streamGrants = $grants->whereNotNull('stream');
        $streams = $streamGrants->pluck('stream')->unique()->values()->all();
        $streamClasses = $streamGrants->pluck('class')->unique()->values()->all();

        return $query->where(fn (Builder $q) => $q->whereIn($classColumn, $wholeClasses ?: [0])
            ->orWhereIn($streamColumn, $streams ?: [0])
            ->orWhere(fn (Builder $q) => $q->whereIn($classColumn, $streamClasses ?: [0])->whereNull($streamColumn)));
    }
}

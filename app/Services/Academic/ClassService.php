<?php

namespace App\Services\Academic;

use App\Enums\People\EmploymentStatus;
use App\Enums\Permission;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Academic\Subject;
use App\Models\Academic\TeachingAssignment;
use App\Models\People\StaffMember;
use App\Models\People\StudentClassAssignment;
use App\Models\People\StudentEnrolment;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Classes, their streams and the subjects taught in them. A class or stream that has ever had students is part of
 * academic history: it can be made inactive but not deleted.
 */
class ClassService
{
    use AuthorizesActions;

    public function __construct(private readonly SchoolContext $context, private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data): SchoolClass
    {
        $this->authorize($actor, Permission::ClassesCreate);
        $this->assertTeacher($data['class_teacher_id'] ?? null);

        return $this->saving('school_class', function () use ($actor, $data) {
            $class = SchoolClass::query()->create($data);
            $this->audit->record('classes.created', $class, ['name' => $class->name, 'code' => $class->code], actor: $actor);

            return $class;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, SchoolClass $class, array $data): SchoolClass
    {
        $this->authorize($actor, Permission::ClassesUpdate);
        $this->assertTeacher($data['class_teacher_id'] ?? null);

        if (isset($data['capacity']) && $data['capacity'] !== null) {
            $enrolled = StudentEnrolment::query()->active()->where('school_class_id', $class->getKey())->count();

            if ((int) $data['capacity'] < $enrolled) {
                throw ValidationException::withMessages(['capacity' => "The class has {$enrolled} active students; the capacity cannot be lower."]);
            }
        }

        return $this->saving('school_class', function () use ($actor, $class, $data) {
            $class->fill($data);
            $changed = array_keys($class->getDirty());
            $class->save();

            if ($changed !== []) {
                $this->audit->record('classes.updated', $class, ['fields' => $changed], actor: $actor);
            }

            return $class;
        });
    }

    public function delete(User $actor, SchoolClass $class): void
    {
        $this->authorize($actor, Permission::ClassesDelete);

        $used = StudentEnrolment::query()->where('school_class_id', $class->getKey())->exists()
            || StudentClassAssignment::query()->where('school_class_id', $class->getKey())->exists();

        if ($used) {
            throw ValidationException::withMessages(['class' => 'This class has enrolment history and cannot be deleted. Make it inactive instead.']);
        }

        if (TeachingAssignment::query()->where('school_class_id', $class->getKey())->exists()) {
            throw ValidationException::withMessages(['class' => 'Remove the teachers assigned to this class first.']);
        }

        DB::transaction(function () use ($actor, $class) {
            DB::table('class_subject')->where('school_id', $this->context->idOrFail())->where('school_class_id', $class->getKey())->delete();
            ClassStream::query()->where('school_class_id', $class->getKey())->delete();
            $class->delete();
            $this->audit->record('classes.deleted', $class, ['name' => $class->name, 'code' => $class->code], actor: $actor);
        });
    }

    /**
     * @param  array{name: string, capacity?: int|null, status?: string, class_teacher_id?: int|null}  $data
     */
    public function saveStream(User $actor, SchoolClass $class, array $data, ?ClassStream $stream = null): ClassStream
    {
        $this->authorize($actor, Permission::ClassesUpdate);
        $this->assertTeacher($data['class_teacher_id'] ?? null);

        if ($stream !== null && (int) $stream->school_class_id !== (int) $class->getKey()) {
            abort(404);
        }

        return $this->saving('stream', function () use ($actor, $class, $data, $stream) {
            $stream ??= (new ClassStream)->forceFill(['school_class_id' => $class->getKey()]);
            $created = ! $stream->exists;
            $stream->fill($data)->save();

            $this->audit->record($created ? 'classes.stream_created' : 'classes.stream_updated', $class, ['stream' => $stream->name], actor: $actor);

            return $stream;
        });
    }

    public function deleteStream(User $actor, SchoolClass $class, ClassStream $stream): void
    {
        $this->authorize($actor, Permission::ClassesUpdate);
        abort_unless((int) $stream->school_class_id === (int) $class->getKey(), 404);

        $used = StudentEnrolment::query()->where('class_stream_id', $stream->getKey())->exists()
            || StudentClassAssignment::query()->where('class_stream_id', $stream->getKey())->exists();

        if ($used) {
            throw ValidationException::withMessages(['stream' => 'This stream has enrolment history and cannot be deleted. Make it inactive instead.']);
        }

        $stream->delete();
        $this->audit->record('classes.stream_deleted', $class, ['stream' => $stream->name], actor: $actor);
    }

    /**
     * Replaces the subjects taught in a class. Subject ids are resolved within the current school.
     *
     * @param  array<int, array{subject_id: int, is_compulsory?: bool}>  $subjects
     */
    public function syncSubjects(User $actor, SchoolClass $class, array $subjects): void
    {
        $this->authorize($actor, Permission::ClassesUpdate);

        $wanted = collect($subjects)->keyBy(fn (array $s) => (int) $s['subject_id']);
        $found = Subject::query()->whereKey($wanted->keys())->pluck('id');

        if ($found->count() !== $wanted->count()) {
            throw ValidationException::withMessages(['subjects' => 'Choose subjects of this school.']);
        }

        DB::transaction(function () use ($actor, $class, $wanted) {
            $schoolId = $this->context->idOrFail();
            DB::table('class_subject')->where('school_id', $schoolId)->where('school_class_id', $class->getKey())
                ->whereNotIn('subject_id', $wanted->keys())->delete();

            DB::table('class_subject')->upsert($wanted->map(fn (array $s, int $id) => [
                'school_id' => $schoolId,
                'school_class_id' => $class->getKey(),
                'subject_id' => $id,
                'is_compulsory' => (bool) ($s['is_compulsory'] ?? true),
                'created_at' => now(),
                'updated_at' => now(),
            ])->values()->all(), ['school_class_id', 'subject_id'], ['is_compulsory', 'updated_at']);

            $this->audit->record('classes.subjects_updated', $class, ['subjects' => $wanted->count()], actor: $actor);
        });
    }

    private function assertTeacher(mixed $id): void
    {
        if ($id === null || $id === '') {
            return;
        }

        $ok = StaffMember::query()->teachers()->whereKey($id)->where('employment_status', EmploymentStatus::Active->value)->exists();

        if (! $ok) {
            throw ValidationException::withMessages(['class_teacher_id' => 'Choose an active teacher of this school.']);
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function saving(string $what, callable $callback): mixed
    {
        try {
            return DB::transaction($callback);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => $what === 'stream' ? 'This class already has a stream with this name.' : 'Another class already uses this name or code.']);
        }
    }
}

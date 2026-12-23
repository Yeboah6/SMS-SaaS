<?php

namespace App\Services\Academic;

use App\Enums\Permission;
use App\Models\Academic\Subject;
use App\Models\Academic\TeachingAssignment;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The school's subject catalogue. A subject used by classes or teachers is made inactive rather than deleted. */
class SubjectService
{
    use AuthorizesActions;

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data): Subject
    {
        $this->authorize($actor, Permission::SubjectsCreate);

        return $this->saving(function () use ($actor, $data) {
            $subject = Subject::query()->create($data);
            $this->audit->record('subjects.created', $subject, ['name' => $subject->name, 'code' => $subject->code], actor: $actor);

            return $subject;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, Subject $subject, array $data): Subject
    {
        $this->authorize($actor, Permission::SubjectsUpdate);

        return $this->saving(function () use ($actor, $subject, $data) {
            $subject->fill($data);
            $changed = array_keys($subject->getDirty());
            $subject->save();

            if ($changed !== []) {
                $this->audit->record('subjects.updated', $subject, ['fields' => $changed], actor: $actor);
            }

            return $subject;
        });
    }

    public function delete(User $actor, Subject $subject): void
    {
        $this->authorize($actor, Permission::SubjectsDelete);

        $used = DB::table('class_subject')->where('school_id', $subject->school_id)->where('subject_id', $subject->getKey())->exists()
            || TeachingAssignment::query()->where('subject_id', $subject->getKey())->exists();

        if ($used) {
            throw ValidationException::withMessages(['subject' => 'This subject is taught in classes or assigned to teachers. Make it inactive instead.']);
        }

        $subject->delete();
        $this->audit->record('subjects.deleted', $subject, ['name' => $subject->name, 'code' => $subject->code], actor: $actor);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function saving(callable $callback): mixed
    {
        try {
            return DB::transaction($callback);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'Another subject already uses this name or code.']);
        }
    }
}

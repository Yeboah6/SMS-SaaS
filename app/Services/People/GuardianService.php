<?php

namespace App\Services\People;

use App\Enums\Permission;
use App\Models\People\Guardian;
use App\Models\People\GuardianStudent;
use App\Models\People\Student;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Parents and guardians, and their links to students. A guardian is a contact record: no login account is created,
 * and an account is never attached because of a matching email address or phone number.
 */
class GuardianService
{
    use AuthorizesActions;

    public const LINK_FLAGS = ['is_primary', 'is_emergency_contact', 'can_pickup', 'receives_academic', 'receives_financial'];

    public function __construct(private readonly PeopleSettings $settings, private readonly AuditLogger $audit) {}

    /**
     * Guardians that look like the same person: same phone number (any of the two), same email, or same full name.
     *
     * @return Collection<int, Guardian>
     */
    public function possibleDuplicates(array $data, ?Guardian $except = null): Collection
    {
        $phones = array_values(array_filter([$data['phone'] ?? null, $data['alternative_phone'] ?? null]));
        $email = isset($data['email']) && $data['email'] !== '' ? strtolower($data['email']) : null;

        return Guardian::query()
            ->when($except, fn ($q) => $q->whereKeyNot($except->getKey()))
            ->where(function ($q) use ($phones, $email, $data) {
                $q->when($phones !== [], fn ($q) => $q->whereIn('phone', $phones)->orWhereIn('alternative_phone', $phones))
                    ->when($email, fn ($q) => $q->orWhere('email', $email))
                    ->orWhere(fn ($q) => $q->where('first_name', $data['first_name'] ?? '')->where('last_name', $data['last_name'] ?? ''));
            })
            ->limit(5)->get();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data, bool $confirmDuplicate = false): Guardian
    {
        $this->authorize($actor, Permission::ParentsCreate);
        $data = $this->normalise($data);
        $this->refuseDuplicates($data, null, $confirmDuplicate);

        return DB::transaction(function () use ($actor, $data) {
            $guardian = new Guardian($data);
            $guardian->forceFill(['created_by' => $actor->getKey()])->save();

            $this->audit->record('parents.created', $guardian, ['name' => $this->name($guardian)], actor: $actor);

            return $guardian;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, Guardian $guardian, array $data, bool $confirmDuplicate = false): Guardian
    {
        $this->authorize($actor, Permission::ParentsUpdate);
        $data = $this->normalise($data);
        $this->refuseDuplicates($data, $guardian, $confirmDuplicate);

        $guardian->fill($data);
        $changed = array_keys($guardian->getDirty());
        $guardian->save();

        if ($changed !== []) {
            $this->audit->record('parents.updated', $guardian, ['fields' => $changed], actor: $actor);
        }

        return $guardian;
    }

    /** Only a guardian with no student links can be deleted (soft delete). */
    public function delete(User $actor, Guardian $guardian): void
    {
        $this->authorize($actor, Permission::ParentsDelete);

        if (GuardianStudent::query()->where('guardian_id', $guardian->getKey())->exists()) {
            throw ValidationException::withMessages(['guardian' => 'Remove this parent from their students before deleting the record.']);
        }

        $guardian->delete();
        $this->audit->record('parents.deleted', $guardian, ['name' => $this->name($guardian)], actor: $actor);
    }

    /**
     * Links a guardian to a student, or updates an existing link. Marking a link primary clears the student's
     * previous primary contact in the same transaction (at most one primary per student, database enforced).
     * The student's first guardian becomes the primary contact.
     *
     * @param  array{relationship: string, is_primary?: bool, is_emergency_contact?: bool, can_pickup?: bool, receives_academic?: bool, receives_financial?: bool, notes?: string|null}  $link
     */
    public function link(User $actor, Student $student, Guardian $guardian, array $link): GuardianStudent
    {
        $this->authorize($actor, Permission::ParentsManageRelationships);

        if (! in_array($link['relationship'], $this->settings->relationshipTypes(), true)) {
            throw ValidationException::withMessages(['relationship' => 'Choose one of the school\'s relationship types.']);
        }

        return DB::transaction(function () use ($actor, $student, $guardian, $link) {
            Student::query()->whereKey($student->getKey())->lockForUpdate()->first();

            $existing = GuardianStudent::query()->where('student_id', $student->getKey())->where('guardian_id', $guardian->getKey())->first();
            $hasPrimary = GuardianStudent::query()->where('student_id', $student->getKey())->where('is_primary', true)
                ->when($existing, fn ($q) => $q->whereKeyNot($existing->getKey()))->exists();
            $primary = (bool) ($link['is_primary'] ?? false) || (! $hasPrimary && $existing === null);

            if ($primary) {
                GuardianStudent::query()->where('student_id', $student->getKey())->where('is_primary', true)
                    ->when($existing, fn ($q) => $q->whereKeyNot($existing->getKey()))->update(['is_primary' => false, 'updated_at' => now()]);
            }

            $attributes = [
                'relationship' => $link['relationship'],
                'is_primary' => $primary,
                'is_emergency_contact' => (bool) ($link['is_emergency_contact'] ?? false),
                'can_pickup' => (bool) ($link['can_pickup'] ?? false),
                'receives_academic' => (bool) ($link['receives_academic'] ?? true),
                'receives_financial' => (bool) ($link['receives_financial'] ?? false),
                'notes' => $link['notes'] ?? null,
            ];

            try {
                $pivot = $existing ?? (new GuardianStudent)->forceFill(['student_id' => $student->getKey(), 'guardian_id' => $guardian->getKey()]);
                $pivot->forceFill($attributes)->save();
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['guardian' => 'This parent is already linked to the student, or another primary contact was set at the same time. Reload and try again.']);
            }

            $this->audit->record($existing ? 'parents.link_updated' : 'parents.linked', $student, [
                'guardian' => $guardian->public_id,
                'relationship' => $attributes['relationship'],
                'flags' => array_keys(array_filter(array_intersect_key($attributes, array_flip(self::LINK_FLAGS)))),
            ], actor: $actor);

            return $pivot;
        });
    }

    public function unlink(User $actor, Student $student, Guardian $guardian): void
    {
        $this->authorize($actor, Permission::ParentsManageRelationships);

        $deleted = GuardianStudent::query()->where('student_id', $student->getKey())->where('guardian_id', $guardian->getKey())->delete();

        if ($deleted > 0) {
            $this->audit->record('parents.unlinked', $student, ['guardian' => $guardian->public_id], actor: $actor);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function refuseDuplicates(array $data, ?Guardian $except, bool $confirmed): void
    {
        if ($confirmed) {
            return;
        }

        $duplicate = $this->possibleDuplicates($data, $except)->first(fn (Guardian $g) => in_array($g->phone, array_filter([$data['phone'] ?? null, $data['alternative_phone'] ?? null]), true)
            || ($g->email !== null && strcasecmp($g->email, (string) ($data['email'] ?? '')) === 0));

        if ($duplicate !== null) {
            throw ValidationException::withMessages(['phone' => "{$this->name($duplicate)} already has this phone number or email address. Link the existing parent instead, or confirm that this is a different person."]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalise(array $data): array
    {
        if (isset($data['email'])) {
            $data['email'] = strtolower(trim((string) $data['email'])) ?: null;
        }

        foreach (['phone', 'alternative_phone'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = preg_replace('/[^\d+]/', '', (string) $data[$key]) ?: null;
            }
        }

        return $data;
    }

    private function name(Guardian $guardian): string
    {
        return trim("{$guardian->first_name} {$guardian->last_name}");
    }
}

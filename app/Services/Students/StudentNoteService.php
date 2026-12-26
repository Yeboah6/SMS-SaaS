<?php

namespace App\Services\Students;

use App\Enums\People\NoteCategory;
use App\Enums\People\NoteVisibility;
use App\Enums\Permission;
use App\Enums\SchoolFileCategory;
use App\Enums\Storage\StorageCategory;
use App\Models\People\Student;
use App\Models\People\StudentNote;
use App\Models\People\StudentNoteRevision;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
use App\Services\Storage\SchoolStorageUsage;
use App\Services\Tenancy\SchoolStorage;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\File;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Notes on a student's record. Bodies are encrypted at rest and never written to the audit log. Each edit keeps the
 * previous version as a revision; deletion is a soft delete. Who may read a note depends on its visibility.
 */
class StudentNoteService
{
    use AuthorizesActions;

    public function __construct(private readonly SchoolStorage $storage, private readonly AuditLogger $audit, private readonly SchoolStorageUsage $usage) {}

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:150'],
            'body' => ['required', 'string', 'max:10000'],
            'category' => ['required', 'in:'.implode(',', NoteCategory::values())],
            'visibility' => ['required', 'in:'.implode(',', NoteVisibility::values())],
            'follow_up_on' => ['nullable', 'date'],
            'attachment' => ['nullable', File::types(config('people.documents.types'))->max((int) config('people.documents.max_kb'))],
        ];
    }

    /**
     * @return list<NoteVisibility>
     */
    public function visibleTo(User $user): array
    {
        return array_values(array_filter(NoteVisibility::cases(), fn (NoteVisibility $v) => $v->permission() === null || $user->hasPermissionTo($v->permission()->value)));
    }

    public function canRead(User $user, StudentNote $note): bool
    {
        return in_array($note->visibility, $this->visibleTo($user), true);
    }

    /** Authors manage their own notes; holders of students.view_restricted_notes manage every note. */
    public function canManage(User $user, StudentNote $note): bool
    {
        return $this->allows($user, Permission::StudentsManageNotes)
            && $this->canRead($user, $note)
            && ((int) $note->created_by === (int) $user->getKey() || $this->allows($user, Permission::StudentsViewRestrictedNotes));
    }

    /**
     * @param  array{title: string, body: string, category: string, visibility: string, follow_up_on?: string|null}  $data
     */
    public function create(User $actor, Student $student, array $data, ?UploadedFile $attachment = null): StudentNote
    {
        $this->authorize($actor, Permission::StudentsManageNotes);
        $this->assertCanUse($actor, NoteVisibility::from($data['visibility']));

        return DB::transaction(function () use ($actor, $student, $data, $attachment) {
            $note = (new StudentNote)->forceFill([
                'student_id' => $student->getKey(),
                'title' => $data['title'],
                'body' => $data['body'],
                'category' => $data['category'],
                'visibility' => $data['visibility'],
                'follow_up_on' => $data['follow_up_on'] ?? null,
                'created_by' => $actor->getKey(),
            ]);

            if ($attachment !== null) {
                $this->attach($note, $student, $attachment);
            }

            $note->save();
            $this->audit->record('students.note_created', $student, $this->summary($note), actor: $actor);

            return $note;
        });
    }

    /**
     * @param  array{title: string, body: string, category: string, visibility: string, follow_up_on?: string|null}  $data
     */
    public function update(User $actor, StudentNote $note, array $data): StudentNote
    {
        $this->assertManage($actor, $note);
        $this->assertCanUse($actor, NoteVisibility::from($data['visibility']));

        return DB::transaction(function () use ($actor, $note, $data) {
            (new StudentNoteRevision)->forceFill([
                'student_note_id' => $note->getKey(),
                'title' => $note->title,
                'body' => $note->body,
                'category' => $note->category->value,
                'visibility' => $note->visibility->value,
                'edited_by' => $actor->getKey(),
            ])->save();

            $note->forceFill([
                'title' => $data['title'],
                'body' => $data['body'],
                'category' => $data['category'],
                'visibility' => $data['visibility'],
                'follow_up_on' => $data['follow_up_on'] ?? null,
                'updated_by' => $actor->getKey(),
            ])->save();

            $this->audit->record('students.note_updated', $note->student, $this->summary($note), actor: $actor);

            return $note;
        });
    }

    public function delete(User $actor, StudentNote $note): void
    {
        $this->assertManage($actor, $note);

        $note->forceFill(['deleted_by' => $actor->getKey()])->save();
        $note->delete();

        $this->audit->record('students.note_deleted', $note->student, $this->summary($note), actor: $actor);
    }

    public function attachment(User $actor, StudentNote $note): StreamedResponse
    {
        if (! $this->canRead($actor, $note) || $note->attachment_path === null) {
            abort(404);
        }

        $path = $this->storage->assertOwned($note->attachment_path);

        abort_unless($this->storage->disk()->exists($path), 404);

        return $this->storage->disk()->download($path, $note->attachment_name, ['Content-Type' => $note->attachment_mime ?? 'application/octet-stream']);
    }

    private function attach(StudentNote $note, Student $student, UploadedFile $file): void
    {
        $directory = $this->storage->directory(SchoolFileCategory::Students).'/'.$student->public_id.'/notes';
        // Phase 13: counted against the school's storage quota (refused when it does not fit).
        $path = $this->usage->store(StorageCategory::Notes, $directory, $file, Str::ulid()->toBase32().'.'.strtolower($file->guessExtension() ?: $file->getClientOriginalExtension()), owner: $student, field: 'attachment');

        $note->forceFill([
            'attachment_path' => $path,
            'attachment_name' => Str::limit($file->getClientOriginalName(), 180, ''),
            'attachment_mime' => $file->getMimeType(),
            'attachment_size' => $file->getSize(),
        ]);
    }

    private function assertCanUse(User $actor, NoteVisibility $visibility): void
    {
        $this->authorize($actor, $visibility->permission() ?? Permission::StudentsManageNotes, 'You cannot create notes with this visibility.');
    }

    private function assertManage(User $actor, StudentNote $note): void
    {
        if (! $this->canRead($actor, $note)) {
            abort(404);
        }

        if (! $this->canManage($actor, $note)) {
            throw new AuthorizationException('Only the author or an administrator can change this note.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(StudentNote $note): array
    {
        return ['note' => $note->public_id, 'category' => $note->category->value, 'visibility' => $note->visibility->value];
    }
}

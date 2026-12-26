<?php

namespace App\Services\People;

use App\Enums\People\DocumentType;
use App\Enums\Permission;
use App\Enums\SchoolFileCategory;
use App\Enums\Storage\StorageCategory;
use App\Models\People\SchoolDocument;
use App\Models\People\StaffMember;
use App\Models\People\Student;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Storage\SchoolStorageUsage;
use App\Services\Tenancy\SchoolStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\File;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Private documents of students and staff. Files live on the private school disk under the school's own folder with
 * random names; the stored path is never sent to the browser, and downloads go through an authorised route.
 * File contents are never logged; the audit log records only type, name, size and checksum.
 */
class SchoolDocumentService
{
    use AuthorizesActions;

    public function __construct(private readonly SchoolStorage $storage, private readonly AuditLogger $audit, private readonly SchoolStorageUsage $usage) {}

    /**
     * @return array<string, mixed>
     */
    public static function rules(bool $forStaff): array
    {
        return [
            'type' => ['required', 'in:'.implode(',', array_map(fn (DocumentType $t) => $t->value, $forStaff ? DocumentType::forStaff() : DocumentType::forStudents()))],
            'title' => ['required', 'string', 'max:150'],
            'file' => ['required', File::types(config('people.documents.types'))->max((int) config('people.documents.max_kb'))],
        ];
    }

    public function upload(User $actor, Student|StaffMember $owner, DocumentType $type, string $title, UploadedFile $file): SchoolDocument
    {
        $this->authorize($actor, $this->permission($owner));

        $category = $owner instanceof Student ? SchoolFileCategory::Students : SchoolFileCategory::Staff;
        $directory = $this->storage->directory($category).'/'.$owner->public_id.'/documents';
        $name = Str::ulid()->toBase32().'.'.strtolower($file->guessExtension() ?: $file->getClientOriginalExtension());
        // Phase 13: counted against the school's storage quota (refused when it does not fit).
        $path = $this->usage->store($owner instanceof Student ? StorageCategory::StudentDocuments : StorageCategory::StaffDocuments, $directory, $file, $name, $actor, owner: $owner);

        try {
            return DB::transaction(function () use ($actor, $owner, $type, $title, $file, $path) {
                $document = (new SchoolDocument)->forceFill([
                    'student_id' => $owner instanceof Student ? $owner->getKey() : null,
                    'staff_member_id' => $owner instanceof StaffMember ? $owner->getKey() : null,
                    'type' => $type,
                    'title' => $title,
                    'path' => $path,
                    'original_name' => Str::limit($file->getClientOriginalName(), 180, ''),
                    'mime_type' => $file->getMimeType(),
                    'size' => $file->getSize(),
                    'sha256' => hash_file('sha256', $file->getRealPath()),
                    'uploaded_by' => $actor->getKey(),
                ]);
                $document->save();

                $this->audit->record('documents.uploaded', $document, $this->summary($document, $owner), actor: $actor);

                return $document;
            });
        } catch (\Throwable $e) {
            $this->usage->delete($path, $actor);

            throw $e;
        }
    }

    public function download(User $actor, Student|StaffMember $owner, SchoolDocument $document): StreamedResponse
    {
        $this->assertBelongs($owner, $document);
        $this->authorize($actor, $owner instanceof Student ? Permission::StudentsView : Permission::StaffView);
        abort_unless($this->canSee($actor, $document), 404);

        $path = $this->storage->assertOwned($document->path);

        if (! $this->storage->disk()->exists($path)) {
            abort(404);
        }

        $this->audit->record('documents.downloaded', $document, $this->summary($document, $owner), actor: $actor);

        return $this->storage->disk()->download($path, $document->original_name, ['Content-Type' => $document->mime_type ?? 'application/octet-stream']);
    }

    /** Soft delete: the file is kept for the retention period and the record stays in the audit trail. */
    public function delete(User $actor, Student|StaffMember $owner, SchoolDocument $document, ?string $reason): void
    {
        $this->assertBelongs($owner, $document);
        $this->authorize($actor, $this->permission($owner));

        $document->forceFill(['deleted_by' => $actor->getKey()])->save();
        $document->delete();

        $this->audit->record('documents.deleted', $document, $this->summary($document, $owner) + ['reason' => $reason], actor: $actor);
    }

    /** A student's medical documents are shown only to holders of students.view_sensitive, like the medical details. */
    public function canSee(User $user, SchoolDocument $document): bool
    {
        return $document->student_id === null || $document->type !== DocumentType::Medical || $this->allows($user, Permission::StudentsViewSensitive);
    }

    private function permission(Student|StaffMember $owner): Permission
    {
        return $owner instanceof Student ? Permission::StudentsManageDocuments : Permission::StaffManageDocuments;
    }

    /** A document reached through another person's URL is treated as not found. */
    private function assertBelongs(Student|StaffMember $owner, SchoolDocument $document): void
    {
        $column = $owner instanceof Student ? 'student_id' : 'staff_member_id';

        if ((int) $document->getAttribute($column) !== (int) $owner->getKey()) {
            abort(404);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(SchoolDocument $document, Student|StaffMember $owner): array
    {
        return [
            'owner' => $owner instanceof Student ? 'student:'.$owner->admission_number : 'staff:'.$owner->staff_number,
            'type' => $document->type->value,
            'title' => $document->title,
            'size' => $document->size,
            'sha256' => $document->sha256,
        ];
    }
}

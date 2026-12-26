<?php

namespace App\Services\People;

use App\Enums\Permission;
use App\Enums\SchoolFileCategory;
use App\Enums\Storage\StorageCategory;
use App\Models\People\StaffMember;
use App\Models\People\Student;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Storage\SchoolStorageUsage;
use App\Services\Tenancy\SchoolStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\File;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Student and staff photos on the private school disk, served only through authorised routes. */
class ProfilePhotoService
{
    use AuthorizesActions;

    public function __construct(private readonly SchoolStorage $storage, private readonly AuditLogger $audit, private readonly SchoolStorageUsage $usage) {}

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return ['photo' => ['required', File::image()->types(['jpg', 'jpeg', 'png', 'webp'])->max((int) config('people.photos.max_kb'))]];
    }

    public function store(User $actor, Student|StaffMember $person, UploadedFile $photo): void
    {
        $this->authorize($actor, $person instanceof Student ? Permission::StudentsUpdate : ($person->isTeacher() ? Permission::TeachersUpdate : Permission::StaffUpdate));

        $category = $person instanceof Student ? SchoolFileCategory::Students : SchoolFileCategory::Staff;
        // Phase 13: counted against the school's storage quota; the replaced photo is released.
        $previous = $person->photo_path;
        $path = $this->usage->store(StorageCategory::Photos, $this->storage->directory($category).'/'.$person->public_id.'/photo', $photo,
            Str::ulid()->toBase32().'.'.$photo->extension(), $actor, $previous, $person, field: 'photo');

        $person->forceFill(['photo_path' => $path])->save();

        if ($previous !== null) {
            $this->usage->delete($previous, $actor);
        }

        $this->audit->record($person instanceof Student ? 'students.photo_updated' : 'staff.photo_updated', $person, ['size' => $photo->getSize()], actor: $actor);
    }

    public function response(Student|StaffMember $person): StreamedResponse
    {
        if ($person->photo_path === null || ! $this->storage->disk()->exists($path = $this->storage->assertOwned($person->photo_path))) {
            abort(404);
        }

        return $this->storage->disk()->response($path, null, ['Cache-Control' => 'private, max-age=300']);
    }
}

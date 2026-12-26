<?php

use App\Enums\People\DocumentType;
use App\Enums\SchoolRole;
use App\Models\Audit\SchoolAuditLog;
use App\Models\People\SchoolDocument;
use App\Models\People\StudentNote;
use App\Models\People\StudentNoteRevision;
use App\Models\User;
use App\Services\People\SchoolDocumentService;
use App\Services\Students\StudentNoteService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->fixture = peopleSchools();
    $this->bright = $this->fixture['bright'];
    $this->manager = schoolManager($this->bright);
    $this->student = makeApplicant($this->bright, $this->manager);
    $this->url = BRIGHT_SCHOOL."/students/{$this->student->public_id}";
    $this->disk = Storage::fake(config('tenancy.storage.disk'));
});

function showProps($test, User $user): array
{
    return $test->actingAs($user)->get($test->url)->assertOk()->viewData('page')['props'];
}

it('shows each note only to the people its visibility allows', function () {
    // Phase 12: teachers reach only the students of their own classes, so the teacher teaches this student's class; a
    // teacher of no class does not reach the student at all.
    $this->actingAs(schoolManager($this->bright, SchoolRole::Teacher))->get($this->url)->assertNotFound();
    $teacher = teacherOf($this->bright, $this->manager, $this->student);
    $accountant = schoolManager($this->bright, SchoolRole::Accountant);

    foreach (['general', 'academic', 'restricted'] as $visibility) {
        inSchool($this->bright, fn () => app(StudentNoteService::class)->create($this->manager, $this->student, [
            'title' => ucfirst($visibility).' note', 'body' => "Body of the {$visibility} note", 'category' => 'welfare', 'visibility' => $visibility,
        ]));
    }

    $titles = fn (User $user) => collect(showProps($this, $user)['notes'])->pluck('title')->sort()->values()->all();
    expect($titles($this->manager))->toBe(['Academic note', 'General note', 'Restricted note'])
        ->and($titles($teacher))->toBe(['Academic note', 'General note'])
        ->and($titles($accountant))->toBe(['General note']);

    // A teacher cannot write a restricted note, nor reach one by its id.
    $restricted = inSchool($this->bright, fn () => StudentNote::query()->where('visibility', 'restricted')->sole());
    $this->actingAs($teacher)->post("{$this->url}/notes", ['title' => 'Concern', 'body' => 'Details', 'category' => 'welfare', 'visibility' => 'restricted'])->assertForbidden();
    $this->put("{$this->url}/notes/{$restricted->public_id}", ['title' => 'Changed', 'body' => 'Changed', 'category' => 'welfare', 'visibility' => 'general'])->assertNotFound();
    $this->delete("{$this->url}/notes/{$restricted->public_id}")->assertNotFound();

    // An accountant can view students but cannot write notes at all.
    $this->actingAs($accountant)->post("{$this->url}/notes", ['title' => 'Fees', 'body' => 'Details', 'category' => 'general', 'visibility' => 'general'])->assertForbidden();
});

it('keeps every edit as a revision, soft deletes notes and never logs their content', function () {
    // Phase 12: both teachers teach this student's class (class teacher, then stream teacher).
    $teacher = teacherOf($this->bright, $this->manager, $this->student);
    $this->actingAs($teacher)->post("{$this->url}/notes", ['title' => 'Reading', 'body' => 'Struggles with phonics', 'category' => 'academic', 'visibility' => 'academic'])
        ->assertSessionHasNoErrors();
    $note = inSchool($this->bright, fn () => StudentNote::query()->sole());

    $this->put("{$this->url}/notes/{$note->public_id}", ['title' => 'Reading', 'body' => 'Improving with phonics support', 'category' => 'academic', 'visibility' => 'general'])
        ->assertSessionHasNoErrors();

    $revision = inSchool($this->bright, fn () => StudentNoteRevision::query()->sole());
    expect($revision->body)->toBe('Struggles with phonics')
        ->and($revision->visibility)->toBe('academic')
        ->and($revision->edited_by)->toBe($teacher->id)
        ->and(inSchool($this->bright, fn () => $note->fresh()->body))->toBe('Improving with phonics support')
        ->and(DB::table('student_notes')->value('body'))->not->toContain('phonics')
        ->and(DB::table('student_note_revisions')->value('body'))->not->toContain('phonics');

    // Another teacher can read the note but only its author or an administrator may change it.
    $this->actingAs(teacherOf($this->bright, $this->manager, $this->student))->delete("{$this->url}/notes/{$note->public_id}")->assertForbidden();

    $this->actingAs($teacher)->delete("{$this->url}/notes/{$note->public_id}")->assertSessionHasNoErrors();
    $deleted = inSchool($this->bright, fn () => StudentNote::withTrashed()->sole());
    expect($deleted->trashed())->toBeTrue()->and($deleted->deleted_by)->toBe($teacher->id)
        ->and(showProps($this, $this->manager)['notes'])->toBe([]);

    $logs = inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'like', 'students.note_%')->orderBy('id')->get());
    expect($logs->pluck('action')->all())->toBe(['students.note_created', 'students.note_updated', 'students.note_deleted'])
        ->and(json_encode($logs->pluck('metadata')))->not->toContain('phonics');
});

it('stores documents privately in the school\'s folder and serves them only through authorised routes', function () {
    $other = makeApplicant($this->bright, $this->manager, ['first_name' => 'Kofi']);
    $this->actingAs($this->manager)->post("{$this->url}/documents", [
        'type' => 'birth_certificate', 'title' => 'Birth certificate', 'file' => UploadedFile::fake()->create('birth.pdf', 100, 'application/pdf'),
    ])->assertSessionHasNoErrors();

    $document = inSchool($this->bright, fn () => SchoolDocument::query()->sole());
    expect($document->path)->toStartWith("schools/{$this->bright->id}/students/{$this->student->public_id}/documents/")
        ->and($document->path)->not->toContain('birth')
        ->and($this->disk->exists($document->path))->toBeTrue()
        ->and(json_encode(showProps($this, $this->manager), JSON_UNESCAPED_SLASHES))->not->toContain($document->path);

    $this->get("{$this->url}/documents/{$document->public_id}")->assertOk()->assertDownload('birth.pdf');
    $this->get(BRIGHT_SCHOOL."/students/{$other->public_id}/documents/{$document->public_id}")->assertNotFound();
    $this->delete(BRIGHT_SCHOOL."/students/{$other->public_id}/documents/{$document->public_id}")->assertNotFound();

    // Validation: a staff-only type, a disallowed file type and an oversized file are refused.
    $this->post("{$this->url}/documents", ['type' => 'employment', 'title' => 'Contract', 'file' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')])->assertSessionHasErrors('type');
    $this->post("{$this->url}/documents", ['type' => 'other', 'title' => 'Script', 'file' => UploadedFile::fake()->create('run.exe', 10, 'application/x-msdownload')])->assertSessionHasErrors('file');
    $this->post("{$this->url}/documents", ['type' => 'other', 'title' => 'Big', 'file' => UploadedFile::fake()->create('big.pdf', 6000, 'application/pdf')])->assertSessionHasErrors('file');

    // Teachers may download ordinary documents but not upload or delete them (Phase 12: a teacher of the student's class).
    $teacher = teacherOf($this->bright, $this->manager, $this->student);
    $this->actingAs($teacher)->get("{$this->url}/documents/{$document->public_id}")->assertOk();
    $this->post("{$this->url}/documents", ['type' => 'other', 'title' => 'x', 'file' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')])->assertForbidden();
    $this->delete("{$this->url}/documents/{$document->public_id}")->assertForbidden();

    // Deletion is soft and keeps the file; everything is audited without file contents.
    $this->actingAs($this->manager)->delete("{$this->url}/documents/{$document->public_id}", ['reason' => 'Wrong file'])->assertSessionHasNoErrors();
    expect(inSchool($this->bright, fn () => SchoolDocument::withTrashed()->sole()->trashed()))->toBeTrue()
        ->and($this->disk->exists($document->path))->toBeTrue()
        ->and(inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'like', 'documents.%')->orderBy('id')->pluck('action')->all()))
        ->toBe(['documents.uploaded', 'documents.downloaded', 'documents.downloaded', 'documents.deleted']);
});

it('shows medical documents only to holders of students.view_sensitive', function () {
    $medical = inSchool($this->bright, fn () => app(SchoolDocumentService::class)->upload($this->manager, $this->student, DocumentType::Medical, 'Asthma plan', UploadedFile::fake()->create('plan.pdf', 20, 'application/pdf')));
    // Phase 12: a teacher of the student's class (teachers reach only their own classes).
    $teacher = teacherOf($this->bright, $this->manager, $this->student);

    expect(collect(showProps($this, $this->manager)['documents'])->pluck('title')->all())->toBe(['Asthma plan'])
        ->and(showProps($this, $teacher)['documents'])->toBe([]);

    $this->actingAs($teacher)->get("{$this->url}/documents/{$medical->public_id}")->assertNotFound();
    $this->actingAs($this->manager)->get("{$this->url}/documents/{$medical->public_id}")->assertOk();
});

it('keeps profile photos private to the school', function () {
    $this->actingAs($this->manager)->post("{$this->url}/photo", ['photo' => UploadedFile::fake()->image('me.png', 80, 80)])->assertSessionHasNoErrors();
    $path = inSchool($this->bright, fn () => $this->student->fresh()->photo_path);

    expect($path)->toStartWith("schools/{$this->bright->id}/students/")->and($this->disk->exists($path))->toBeTrue();
    $this->get("{$this->url}/photo")->assertOk();
    $this->post("{$this->url}/photo", ['photo' => UploadedFile::fake()->create('me.pdf', 10, 'application/pdf')])->assertSessionHasErrors('photo');

    app('auth')->forgetGuards();
    $this->get("{$this->url}/photo")->assertRedirect();
});

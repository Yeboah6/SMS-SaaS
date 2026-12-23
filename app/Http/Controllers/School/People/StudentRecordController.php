<?php

namespace App\Http\Controllers\School\People;

use App\Enums\People\DocumentType;
use App\Http\Controllers\Controller;
use App\Models\People\Guardian;
use App\Models\People\SchoolDocument;
use App\Models\People\Student;
use App\Models\People\StudentNote;
use App\Services\People\GuardianService;
use App\Services\People\SchoolDocumentService;
use App\Services\Students\StudentNoteService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Notes, documents and guardian links on a student's record. Nested records are always looked up through the
 * student in the URL, so changing an id in the URL cannot reach another student's note, document or guardian link.
 */
class StudentRecordController extends Controller
{
    public function storeNote(Request $request, Student $student, StudentNoteService $notes): RedirectResponse
    {
        $data = $request->validate(StudentNoteService::rules());
        $notes->create($request->user(), $student, $data, $request->file('attachment'));

        return back()->with('success', 'Note added.');
    }

    public function updateNote(Request $request, Student $student, string $note, StudentNoteService $notes): RedirectResponse
    {
        $data = $request->validate(array_diff_key(StudentNoteService::rules(), ['attachment' => 1]));
        $notes->update($request->user(), $this->note($student, $note), $data);

        return back()->with('success', 'Note updated. The previous version is kept.');
    }

    public function destroyNote(Request $request, Student $student, string $note, StudentNoteService $notes): RedirectResponse
    {
        $notes->delete($request->user(), $this->note($student, $note));

        return back()->with('success', 'Note deleted.');
    }

    public function noteAttachment(Request $request, Student $student, string $note, StudentNoteService $notes): StreamedResponse
    {
        return $notes->attachment($request->user(), $this->note($student, $note));
    }

    public function storeDocument(Request $request, Student $student, SchoolDocumentService $documents): RedirectResponse
    {
        $data = $request->validate(SchoolDocumentService::rules(forStaff: false));
        $documents->upload($request->user(), $student, DocumentType::from($data['type']), $data['title'], $data['file']);

        return back()->with('success', 'Document uploaded.');
    }

    public function downloadDocument(Request $request, Student $student, SchoolDocument $document, SchoolDocumentService $documents): StreamedResponse
    {
        return $documents->download($request->user(), $student, $document);
    }

    public function destroyDocument(Request $request, Student $student, SchoolDocument $document, SchoolDocumentService $documents): RedirectResponse
    {
        $documents->delete($request->user(), $student, $document, $request->validate(['reason' => ['nullable', 'string', 'max:255']])['reason'] ?? null);

        return back()->with('success', 'Document deleted.');
    }

    /** Links an existing guardian (by public id) or creates a new guardian and links them. */
    public function linkGuardian(Request $request, Student $student, GuardianService $guardians): RedirectResponse
    {
        $data = $request->validate([
            'guardian_id' => ['nullable', 'string', 'size:26'],
            'guardian' => ['required_without:guardian_id', 'array'],
            ...collect(GuardianController::rules())->mapWithKeys(fn ($rules, $key) => ["guardian.{$key}" => ['exclude_with:guardian_id', ...$rules]])->all(),
            'confirm_duplicate' => ['boolean'],
            ...self::linkRules(),
        ]);

        $guardian = isset($data['guardian_id'])
            ? Guardian::query()->where('public_id', $data['guardian_id'])->firstOrFail()
            : $guardians->create($request->user(), $data['guardian'], $request->boolean('confirm_duplicate'));

        $guardians->link($request->user(), $student, $guardian, $data);

        return back()->with('success', 'Parent linked.');
    }

    public function updateGuardian(Request $request, Student $student, Guardian $guardian, GuardianService $guardians): RedirectResponse
    {
        abort_unless($student->guardians()->whereKey($guardian->getKey())->exists(), 404);
        $guardians->link($request->user(), $student, $guardian, $request->validate(self::linkRules()));

        return back()->with('success', 'Relationship updated.');
    }

    public function unlinkGuardian(Request $request, Student $student, Guardian $guardian, GuardianService $guardians): RedirectResponse
    {
        $guardians->unlink($request->user(), $student, $guardian);

        return back()->with('success', 'Parent removed from this student.');
    }

    /**
     * @return array<string, mixed>
     */
    public static function linkRules(): array
    {
        return [
            'relationship' => ['required', 'string', 'max:40'],
            'is_primary' => ['boolean'],
            'is_emergency_contact' => ['boolean'],
            'can_pickup' => ['boolean'],
            'receives_academic' => ['boolean'],
            'receives_financial' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    private function note(Student $student, string $publicId): StudentNote
    {
        return StudentNote::query()->where('student_id', $student->getKey())->where('public_id', $publicId)->firstOrFail();
    }
}

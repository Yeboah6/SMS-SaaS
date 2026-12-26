<?php

namespace App\Http\Controllers\School\People;

use App\Enums\People\AdmissionSource;
use App\Enums\People\DocumentType;
use App\Enums\People\Gender;
use App\Enums\People\NoteCategory;
use App\Enums\People\StudentStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsPeople;
use App\Models\People\Guardian;
use App\Models\People\SchoolDocument;
use App\Models\People\Student;
use App\Models\People\StudentEnrolment;
use App\Models\People\StudentNote;
use App\Services\Audit\AuditLogger;
use App\Services\Authorization\InvitationService;
use App\Services\People\NumberingService;
use App\Services\People\PeopleSettings;
use App\Services\People\ProfilePhotoService;
use App\Services\People\SchoolDocumentService;
use App\Services\Students\StudentDirectory;
use App\Services\Students\StudentNoteService;
use App\Services\Students\StudentService;
use App\Services\Subscriptions\CapacityService;
use App\Services\Tenancy\SchoolContext;
use App\Support\PaginatedProps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Student records. Every route runs in the school context: a student, class or note of another school is not found,
 * and the school is never taken from the request.
 */
class StudentController extends Controller
{
    use PresentsPeople;

    public function __construct(
        private readonly StudentService $students,
        private readonly StudentDirectory $directory,
        private readonly SchoolContext $context,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request, CapacityService $capacity): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(StudentStatus::values())],
            'class' => ['nullable', 'integer'],
            'stream' => ['nullable', 'integer'],
            'gender' => ['nullable', Rule::in(Gender::values())],
            'year' => ['nullable', 'integer'],
        ]);

        return Inertia::render('school/students/index', [
            'students' => PaginatedProps::from($this->directory->query($filters, $request->user())->paginate(config('people.per_page'))->withQueryString(), fn (Student $s) => $this->studentRow($s)),
            'filters' => array_map('strval', array_merge(array_fill_keys(StudentDirectory::FILTERS, ''), array_filter($filters, fn ($v) => $v !== null))),
            'options' => $this->placementOptions() + ['statuses' => StudentStatus::options(), 'genders' => Gender::options()],
            'capacity' => $capacity->summary($this->context->schoolOrFail()),
        ]);
    }

    public function create(Request $request, PeopleSettings $settings, NumberingService $numbers): Response
    {
        return Inertia::render('school/students/create', [
            'options' => $this->formOptions() + $this->placementOptions(),
            'admit' => $request->boolean('admit') && $request->user()->hasPermissionTo(Permission::StudentsAdmit->value),
            'numbering' => [
                'manual' => (bool) $settings->get('allow_manual_admission_numbers'),
                'example' => $numbers->admissionExample((int) now()->year),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules() + [
            'admit' => ['boolean'],
            'academic_year_id' => ['exclude_unless:admit,true', 'required', 'integer'],
            'school_class_id' => ['exclude_unless:admit,true', 'required', 'integer'],
            'class_stream_id' => ['exclude_unless:admit,true', 'nullable', 'integer'],
            'enrolled_on' => ['exclude_unless:admit,true', 'nullable', 'date'],
        ]);

        $placement = ($data['admit'] ?? false) ? array_intersect_key($data, array_flip(['academic_year_id', 'school_class_id', 'class_stream_id', 'enrolled_on'])) : null;
        $student = $this->students->create($request->user(), $this->profile($data), $placement);

        return redirect("/school/students/{$student->public_id}")->with('success', $placement ? "{$student->full_name} has been admitted ({$student->admission_number})." : "{$student->full_name} has been added as an applicant.");
    }

    public function show(Request $request, Student $student, StudentNoteService $notes, PeopleSettings $settings, SchoolDocumentService $documents): Response
    {
        $user = $request->user();
        $student->load(['admissionYear', 'currentEnrolment.schoolClass', 'currentEnrolment.stream', 'guardians', 'enrolments.academicYear', 'enrolments.schoolClass', 'enrolments.stream', 'enrolments.assignments.schoolClass', 'enrolments.assignments.stream']);

        return Inertia::render('school/students/show', [
            'student' => $this->studentDetail($student, $user),
            // Phase 12: the student portal account, for staff who manage it.
            'portalAccess' => $user->hasPermissionTo(Permission::StudentsUpdate->value) ? app(InvitationService::class)->portalStatus($student, $user) : null,
            'enrolments' => $student->enrolments->map(fn (StudentEnrolment $e) => $this->enrolmentRow($e))->all(),
            'currentEnrolment' => $student->currentEnrolment ? [
                'id' => $student->currentEnrolment->public_id,
                'classId' => (string) $student->currentEnrolment->school_class_id,
                'streamId' => $student->currentEnrolment->class_stream_id ? (string) $student->currentEnrolment->class_stream_id : '',
            ] : null,
            'guardians' => $user->hasPermissionTo(Permission::ParentsView->value) ? $student->guardians->map(fn (Guardian $g) => $this->guardianRow($g) + [
                'relationship' => $g->pivot->relationship,
                'isPrimary' => $g->pivot->is_primary,
                'isEmergencyContact' => $g->pivot->is_emergency_contact,
                'canPickup' => $g->pivot->can_pickup,
                'receivesAcademic' => $g->pivot->receives_academic,
                'receivesFinancial' => $g->pivot->receives_financial,
                'notes' => $g->pivot->notes,
            ])->all() : null,
            'notes' => $student->notes()->visibleIn($notes->visibleTo($user))->with(['author:id,name', 'editor:id,name'])->withCount('revisions')->limit(100)->get()
                ->map(fn (StudentNote $n) => [
                    'id' => $n->public_id,
                    'title' => $n->title,
                    'body' => $n->body,
                    'category' => $n->category->value,
                    'categoryLabel' => $n->category->label(),
                    'visibility' => $n->visibility->value,
                    'followUpOn' => $n->follow_up_on?->toDateString(),
                    'author' => $n->author?->name,
                    'editor' => $n->editor?->name,
                    'revisions' => $n->revisions_count,
                    'hasAttachment' => $n->attachment_path !== null,
                    'attachmentName' => $n->attachment_name,
                    'canManage' => $notes->canManage($user, $n),
                    'createdAt' => $n->created_at?->toIso8601String(),
                    'updatedAt' => $n->updated_at?->toIso8601String(),
                ])->all(),
            'documents' => $student->documents()->with('uploader:id,name')->get()->filter(fn (SchoolDocument $d) => $documents->canSee($user, $d))->values()->map(fn (SchoolDocument $d) => [
                'id' => $d->public_id,
                'type' => $d->type->label(),
                'title' => $d->title,
                'name' => $d->original_name,
                'size' => $d->size,
                'uploadedBy' => $d->uploader?->name,
                'uploadedAt' => $d->created_at?->toIso8601String(),
            ])->all(),
            'options' => $this->placementOptions() + [
                'relationships' => array_map(fn (string $r) => ['value' => $r, 'label' => ucfirst(str_replace('_', ' ', $r))], $settings->relationshipTypes()),
                'noteCategories' => NoteCategory::options(),
                'noteVisibilities' => array_map(fn ($v) => ['value' => $v->value, 'label' => $v->label()], $notes->visibleTo($user)),
                'documentTypes' => array_map(fn (DocumentType $t) => ['value' => $t->value, 'label' => $t->label()], DocumentType::forStudents()),
                'leavingStatuses' => array_values(array_map(fn ($s) => $s->value, array_filter(StudentStatus::cases(), fn ($s) => $s->leavesSchool()))),
            ],
        ]);
    }

    public function edit(Request $request, Student $student, PeopleSettings $settings): Response
    {
        return Inertia::render('school/students/edit', [
            'student' => $this->studentDetail($student, $request->user()),
            'options' => $this->formOptions(),
            'numbering' => ['manual' => (bool) $settings->get('allow_manual_admission_numbers')],
        ]);
    }

    public function update(Request $request, Student $student): RedirectResponse
    {
        $data = $request->validate($this->rules($student));
        $this->students->update($request->user(), $student, $this->profile($data));

        return redirect("/school/students/{$student->public_id}")->with('success', 'Student record saved.');
    }

    public function destroy(Request $request, Student $student): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        $this->students->delete($request->user(), $student, $data['reason']);

        return redirect('/school/students')->with('success', 'Applicant record deleted.');
    }

    public function export(Request $request): BinaryFileResponse
    {
        $filters = $request->validate([
            'format' => ['required', 'in:csv,xlsx'],
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(StudentStatus::values())],
            'class' => ['nullable', 'integer'],
            'stream' => ['nullable', 'integer'],
            'gender' => ['nullable', Rule::in(Gender::values())],
            'year' => ['nullable', 'integer'],
        ]);

        $export = $this->directory->export($request->user(), $filters, $filters['format']);
        $this->audit->record('students.exported', null, [
            'format' => $filters['format'],
            'rows' => $export['count'],
            'filters' => array_filter(array_diff_key($filters, ['format' => 1])),
            'personal_details' => $export['sensitive'],
        ], actor: $request->user());

        return response()->download($export['path'], 'students-'.now()->format('Y-m-d').'.'.$filters['format'])->deleteFileAfterSend();
    }

    public function photo(Student $student, ProfilePhotoService $photos): StreamedResponse
    {
        return $photos->response($student);
    }

    public function uploadPhoto(Request $request, Student $student, ProfilePhotoService $photos): RedirectResponse
    {
        $photos->store($request->user(), $student, $request->validate(ProfilePhotoService::rules())['photo']);

        return back()->with('success', 'Photo updated.');
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(): array
    {
        return [
            'genders' => Gender::options(),
            'sources' => AdmissionSource::options(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(?Student $student = null): array
    {
        return [
            'admission_number' => ['nullable', 'string', 'max:40'],
            'first_name' => ['required', 'string', 'max:60'],
            'middle_name' => ['nullable', 'string', 'max:60'],
            'last_name' => ['required', 'string', 'max:60'],
            'preferred_name' => ['nullable', 'string', 'max:60'],
            'date_of_birth' => ['nullable', 'date', 'before:today', 'after:1900-01-01'],
            'gender' => ['required', Rule::in(Gender::values())],
            'nationality' => ['nullable', 'string', 'max:60'],
            'place_of_birth' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:32', 'regex:/^\+?[0-9 ()-]{7,20}$/'],
            'email' => ['nullable', 'email', 'max:255'],
            'address_line' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'region' => ['nullable', 'string', 'max:100'],
            'country' => ['nullable', 'string', 'size:2', 'alpha'],
            'postal_address' => ['nullable', 'string', 'max:255'],
            'admission_date' => ['nullable', 'date', 'before_or_equal:today'],
            'admission_source' => ['nullable', Rule::in(AdmissionSource::values())],
            'previous_school' => ['nullable', 'string', 'max:150'],
            'category' => ['nullable', 'string', 'max:60'],
            'medical_information' => ['nullable', 'string', 'max:5000'],
            'support_needs' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function profile(array $data): array
    {
        $profile = array_intersect_key($data, $this->rules());

        if (empty($profile['country'])) {
            unset($profile['country']);
        } else {
            $profile['country'] = strtoupper($profile['country']);
        }

        return $profile;
    }
}

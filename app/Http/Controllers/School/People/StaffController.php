<?php

namespace App\Http\Controllers\School\People;

use App\Enums\People\DocumentType;
use App\Enums\People\EmploymentStatus;
use App\Enums\People\EmploymentType;
use App\Enums\People\Gender;
use App\Enums\People\RecordStatus;
use App\Enums\People\StaffCategory;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsPeople;
use App\Models\Academic\SchoolClass;
use App\Models\Academic\Subject;
use App\Models\Academic\TeachingAssignment;
use App\Models\People\SchoolDocument;
use App\Models\People\StaffIdentity;
use App\Models\People\StaffMember;
use App\Services\Authorization\RoleAssignmentPolicy;
use App\Services\Authorization\RoleManagementService;
use App\Services\People\NumberingService;
use App\Services\People\ProfilePhotoService;
use App\Services\People\SchoolDocumentService;
use App\Services\People\StaffIdentityService;
use App\Services\People\StaffService;
use App\Support\PaginatedProps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Teachers (/school/teachers) and general staff (/school/staff) share this controller and one record type. The route
 * fixes the category; a teacher opened under /staff (or the reverse) is not found. Laravel passes route values by
 * position and adds route defaults after the URL parameters, so $category must follow the URL parameters.
 */
class StaffController extends Controller
{
    use PresentsPeople;

    public function __construct(private readonly StaffService $staff) {}

    public function index(Request $request, StaffCategory $category): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(EmploymentStatus::values())],
            'department' => ['nullable', 'string', 'max:100'],
        ]);
        $search = trim((string) ($filters['search'] ?? ''));
        $like = '%'.addcslashes($search, '%_\\').'%';

        $query = StaffMember::query()->where('category', $category->value)
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like)
                ->orWhere('staff_number', 'like', $like)->orWhere('internal_identity', 'like', $like)->orWhere('phone', 'like', $like)))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('employment_status', $status))
            ->when($filters['department'] ?? null, fn ($q, $department) => $q->where('department', $department))
            ->orderBy('last_name')->orderBy('first_name');

        return Inertia::render('school/staff/index', [
            'category' => $this->category($category),
            'staff' => PaginatedProps::from($query->paginate(config('people.per_page'))->withQueryString(), fn (StaffMember $s) => $this->staffRow($s)),
            'filters' => ['search' => $search, 'status' => $filters['status'] ?? '', 'department' => $filters['department'] ?? ''],
            'options' => [
                'statuses' => EmploymentStatus::options(),
                'departments' => StaffMember::query()->where('category', $category->value)->whereNotNull('department')->distinct()->orderBy('department')->pluck('department')->all(),
            ],
        ]);
    }

    public function create(StaffCategory $category, NumberingService $numbers, StaffIdentityService $identities): Response
    {
        return Inertia::render('school/staff/create', [
            'category' => $this->category($category),
            'options' => $this->options(),
            'numbering' => ['example' => $numbers->staffExample()],
            'identityDomain' => $identities->domain(),
        ]);
    }

    public function store(Request $request, StaffCategory $category): RedirectResponse
    {
        $data = $request->validate($this->rules() + ['create_identity' => ['boolean']]);
        $member = $this->staff->create($request->user(), $category, $this->profile($data), $request->boolean('create_identity'));

        return redirect($this->base($category)."/{$member->public_id}")->with('success', "{$member->full_name} added".($member->internal_identity ? " with the internal identity {$member->internal_identity}." : '.'));
    }

    public function show(Request $request, string $staff, StaffCategory $category, RoleManagementService $roles, RoleAssignmentPolicy $policy): Response
    {
        $member = $this->find($category, $staff);
        $member->load(['user:id,name,email', 'teachingAssignments']);
        $user = $request->user();

        return Inertia::render('school/staff/show', [
            'category' => $this->category($category),
            'member' => $this->staffRow($member) + $this->fields($member) + [
                'account' => $member->user ? ['name' => $member->user->name, 'email' => $member->user->email] : null,
                'invitationPending' => $member->user_id === null && $member->invitation?->status?->value === 'pending',
            ],
            'identities' => $member->identities->map(fn (StaffIdentity $i) => [
                'identity' => $i->identity,
                'status' => $i->status,
                'assignedAt' => $i->assigned_at?->toIso8601String(),
                'retiredAt' => $i->retired_at?->toIso8601String(),
                'reason' => $i->reason,
            ])->all(),
            'assignments' => $member->teachingAssignments()->with(['schoolClass:id,name', 'subject:id,name'])->get()->map(fn (TeachingAssignment $a) => [
                'id' => $a->getKey(),
                'class' => $a->schoolClass?->name,
                'subject' => $a->subject?->name,
            ])->all(),
            'documents' => $member->documents()->with('uploader:id,name')->get()->map(fn (SchoolDocument $d) => [
                'id' => $d->public_id,
                'type' => $d->type->label(),
                'title' => $d->title,
                'name' => $d->original_name,
                'size' => $d->size,
                'uploadedBy' => $d->uploader?->name,
                'uploadedAt' => $d->created_at?->toIso8601String(),
            ])->all(),
            'options' => [
                'statuses' => EmploymentStatus::options(),
                'documentTypes' => array_map(fn (DocumentType $t) => ['value' => $t->value, 'label' => $t->label()], DocumentType::forStaff()),
                'classes' => SchoolClass::query()->where('status', RecordStatus::Active->value)->orderBy('level')->get(['id', 'name'])->map(fn ($c) => ['value' => (string) $c->id, 'label' => $c->name])->all(),
                'subjects' => Subject::query()->where('status', RecordStatus::Active->value)->orderBy('name')->get(['id', 'name'])->map(fn ($s) => ['value' => (string) $s->id, 'label' => $s->name])->all(),
                'roles' => $user->hasPermissionTo(Permission::UsersManage->value)
                    ? $roles->roles()->filter(fn (Role $r) => $policy->canAssign($user, $r))
                        ->map(fn (Role $r) => ['value' => (string) $r->getKey(), 'label' => $r->name])->values()->all()
                    : [],
            ],
        ]);
    }

    public function edit(string $staff, StaffCategory $category): Response
    {
        $member = $this->find($category, $staff);

        return Inertia::render('school/staff/edit', [
            'category' => $this->category($category),
            'member' => ['id' => $member->public_id, 'staffNumber' => $member->staff_number] + $this->fields($member),
            'options' => $this->options(),
        ]);
    }

    public function update(Request $request, string $staff, StaffCategory $category): RedirectResponse
    {
        $member = $this->find($category, $staff);
        $this->staff->update($request->user(), $member, $this->profile($request->validate($this->rules())));

        return redirect($this->base($category)."/{$member->public_id}")->with('success', 'Record saved.');
    }

    public function destroy(Request $request, string $staff, StaffCategory $category): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        $this->staff->delete($request->user(), $this->find($category, $staff), $data['reason']);

        return redirect($this->base($category))->with('success', 'Record deleted.');
    }

    public function employment(Request $request, string $staff, StaffCategory $category): RedirectResponse
    {
        $data = $request->validate([
            'employment_status' => ['required', Rule::in(EmploymentStatus::values())],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'suspend_account' => ['boolean'],
        ]);

        $this->staff->changeEmployment($request->user(), $this->find($category, $staff), EmploymentStatus::from($data['employment_status']), $data['reason'], $request->boolean('suspend_account'));

        return back()->with('success', 'Employment status updated.');
    }

    public function regenerateIdentity(Request $request, string $staff, StaffCategory $category, StaffIdentityService $identities): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        $identity = $identities->regenerate($request->user(), $this->find($category, $staff), $data['reason']);

        return back()->with('success', "New internal identity: {$identity->identity}. The previous one stays reserved.");
    }

    public function createIdentity(Request $request, string $staff, StaffCategory $category, StaffIdentityService $identities): RedirectResponse
    {
        $identity = $identities->assignOnRequest($request->user(), $this->find($category, $staff));

        return back()->with('success', "Internal identity assigned: {$identity->identity}.");
    }

    public function invite(Request $request, string $staff, StaffCategory $category, RoleManagementService $roles): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255'], 'role_id' => ['required', 'integer']]);
        $this->staff->invite($request->user(), $this->find($category, $staff), $data['email'], $roles->find($data['role_id']), $request->getSchemeAndHttpHost());

        return back()->with('success', 'Invitation created. It is sent to the email address you entered, through the configured mail service.');
    }

    public function assignTeaching(Request $request, string $staff, StaffCategory $category): RedirectResponse
    {
        $data = $request->validate(['school_class_id' => ['required', 'integer'], 'subject_id' => ['nullable', 'integer']]);
        $class = SchoolClass::query()->findOrFail($data['school_class_id']);
        $subject = isset($data['subject_id']) ? Subject::query()->findOrFail($data['subject_id']) : null;

        $this->staff->assignTeaching($request->user(), $this->find($category, $staff), $class, $subject);

        return back()->with('success', 'Assignment added.');
    }

    public function removeTeaching(Request $request, string $staff, TeachingAssignment $assignment, StaffCategory $category): RedirectResponse
    {
        $this->staff->removeTeaching($request->user(), $this->find($category, $staff), $assignment);

        return back()->with('success', 'Assignment removed.');
    }

    public function photo(string $staff, StaffCategory $category, ProfilePhotoService $photos): StreamedResponse
    {
        return $photos->response($this->find($category, $staff));
    }

    public function uploadPhoto(Request $request, string $staff, StaffCategory $category, ProfilePhotoService $photos): RedirectResponse
    {
        $photos->store($request->user(), $this->find($category, $staff), $request->validate(ProfilePhotoService::rules())['photo']);

        return back()->with('success', 'Photo updated.');
    }

    public function storeDocument(Request $request, string $staff, StaffCategory $category, SchoolDocumentService $documents): RedirectResponse
    {
        $data = $request->validate(SchoolDocumentService::rules(forStaff: true));
        $documents->upload($request->user(), $this->find($category, $staff), DocumentType::from($data['type']), $data['title'], $data['file']);

        return back()->with('success', 'Document uploaded.');
    }

    public function downloadDocument(Request $request, string $staff, SchoolDocument $document, StaffCategory $category, SchoolDocumentService $documents): StreamedResponse
    {
        return $documents->download($request->user(), $this->find($category, $staff), $document);
    }

    public function destroyDocument(Request $request, string $staff, SchoolDocument $document, StaffCategory $category, SchoolDocumentService $documents): RedirectResponse
    {
        $documents->delete($request->user(), $this->find($category, $staff), $document, $request->validate(['reason' => ['nullable', 'string', 'max:255']])['reason'] ?? null);

        return back()->with('success', 'Document deleted.');
    }

    private function find(StaffCategory $category, string $publicId): StaffMember
    {
        return StaffMember::query()->where('category', $category->value)->where('public_id', $publicId)->firstOrFail();
    }

    private function base(StaffCategory $category): string
    {
        return $category === StaffCategory::Teaching ? '/school/teachers' : '/school/staff';
    }

    /**
     * @return array{value: string, base: string, singular: string, plural: string, permission: string}
     */
    private function category(StaffCategory $category): array
    {
        $teaching = $category === StaffCategory::Teaching;

        return [
            'value' => $category->value,
            'base' => $this->base($category),
            'singular' => $teaching ? 'teacher' : 'staff member',
            'plural' => $teaching ? 'Teachers' : 'Staff',
            'permission' => $teaching ? 'teachers' : 'staff',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function options(): array
    {
        return ['genders' => Gender::options(), 'employmentTypes' => EmploymentType::options()];
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        return [
            'staff_number' => ['nullable', 'string', 'max:30'],
            'first_name' => ['required', 'string', 'max:60'],
            'middle_name' => ['nullable', 'string', 'max:60'],
            'last_name' => ['required', 'string', 'max:60'],
            'gender' => ['nullable', Rule::in(Gender::values())],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'phone' => ['nullable', 'string', 'max:32', 'regex:/^\+?[0-9 ()-]{7,20}$/'],
            'email' => ['nullable', 'email', 'max:255'],
            'address_line' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'region' => ['nullable', 'string', 'max:100'],
            'employment_date' => ['nullable', 'date'],
            'employment_type' => ['required', Rule::in(EmploymentType::values())],
            'job_title' => ['nullable', 'string', 'max:100'],
            'department' => ['nullable', 'string', 'max:100'],
            'qualifications' => ['nullable', 'string', 'max:2000'],
            'certifications' => ['nullable', 'string', 'max:2000'],
            'previous_experience' => ['nullable', 'string', 'max:2000'],
            'specializations' => ['nullable', 'array', 'max:20'],
            'specializations.*' => ['string', 'max:60'],
            'emergency_contact_name' => ['nullable', 'string', 'max:120'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:32'],
            'emergency_contact_relationship' => ['nullable', 'string', 'max:60'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function profile(array $data): array
    {
        return array_intersect_key($data, $this->rules());
    }

    /**
     * @return array<string, mixed>
     */
    private function fields(StaffMember $member): array
    {
        return [
            'firstName' => $member->first_name,
            'middleName' => $member->middle_name,
            'lastName' => $member->last_name,
            'gender' => $member->gender?->value,
            'dateOfBirth' => $member->date_of_birth?->toDateString(),
            'phone' => $member->phone,
            'email' => $member->email,
            'addressLine' => $member->address_line,
            'city' => $member->city,
            'region' => $member->region,
            'employmentDate' => $member->employment_date?->toDateString(),
            'employmentTypeValue' => $member->employment_type?->value,
            'jobTitle' => $member->job_title,
            'department' => $member->department,
            'qualifications' => $member->qualifications,
            'certifications' => $member->certifications,
            'previousExperience' => $member->previous_experience,
            'specializations' => $member->specializations ?? [],
            'emergencyContactName' => $member->emergency_contact_name,
            'emergencyContactPhone' => $member->emergency_contact_phone,
            'emergencyContactRelationship' => $member->emergency_contact_relationship,
            'notes' => $member->notes,
        ];
    }
}

<?php

namespace App\Http\Controllers\School\People;

use App\Enums\People\ContactMethod;
use App\Enums\People\Gender;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsPeople;
use App\Models\People\Guardian;
use App\Models\People\Student;
use App\Services\Authorization\InvitationService;
use App\Services\People\GuardianService;
use App\Support\PaginatedProps;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Parents and guardians: contact records, never automatically given an account. */
class GuardianController extends Controller
{
    use PresentsPeople;

    public function __construct(private readonly GuardianService $guardians) {}

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:60'],
            'middle_name' => ['nullable', 'string', 'max:60'],
            'last_name' => ['required', 'string', 'max:60'],
            'gender' => ['nullable', Rule::in(Gender::values())],
            'phone' => ['required', 'string', 'max:32', 'regex:/^\+?[0-9 ()-]{7,20}$/'],
            'alternative_phone' => ['nullable', 'string', 'max:32', 'regex:/^\+?[0-9 ()-]{7,20}$/'],
            'email' => ['nullable', 'email', 'max:255'],
            'address_line' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'occupation' => ['nullable', 'string', 'max:100'],
            'preferred_contact_method' => ['nullable', Rule::in(ContactMethod::values())],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function index(Request $request): Response
    {
        $search = trim((string) ($request->validate(['search' => ['nullable', 'string', 'max:100']])['search'] ?? ''));

        return Inertia::render('school/parents/index', [
            'guardians' => PaginatedProps::from($this->search($search)->withCount('students')->paginate(config('people.per_page'))->withQueryString(), fn (Guardian $g) => $this->guardianRow($g)),
            'filters' => ['search' => $search],
        ]);
    }

    /** Search used when linking a parent to a student (JSON, school-scoped, limited). */
    public function lookup(Request $request): JsonResponse
    {
        $search = trim((string) ($request->validate(['q' => ['required', 'string', 'min:2', 'max:100']])['q']));

        return response()->json(['results' => $this->search($search)->limit(10)->get()->map(fn (Guardian $g) => $this->guardianRow($g))->all()]);
    }

    public function create(): Response
    {
        return Inertia::render('school/parents/create', ['options' => $this->options()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(self::rules() + ['confirm_duplicate' => ['boolean']]);
        $guardian = $this->guardians->create($request->user(), array_intersect_key($data, self::rules()), $request->boolean('confirm_duplicate'));

        return redirect("/school/parents/{$guardian->public_id}")->with('success', 'Parent added.');
    }

    public function show(Request $request, Guardian $guardian, InvitationService $invitations): Response
    {
        $guardian->load('students.currentEnrolment.schoolClass');

        return Inertia::render('school/parents/show', [
            // Phase 12: the parent portal account (invite, pending invitation, remove).
            'portalAccess' => $invitations->portalStatus($guardian, $request->user()),
            'guardian' => $this->guardianRow($guardian) + $this->fields($guardian) + ['hasAccount' => $guardian->user_id !== null],
            'students' => $guardian->students->map(fn (Student $s) => $this->studentRow($s) + [
                'relationship' => $s->pivot->relationship,
                'isPrimary' => (bool) $s->pivot->is_primary,
                'isEmergencyContact' => (bool) $s->pivot->is_emergency_contact,
                'canPickup' => (bool) $s->pivot->can_pickup,
            ])->all(),
        ]);
    }

    public function edit(Guardian $guardian): Response
    {
        return Inertia::render('school/parents/edit', ['guardian' => ['id' => $guardian->public_id] + $this->fields($guardian), 'options' => $this->options()]);
    }

    public function update(Request $request, Guardian $guardian): RedirectResponse
    {
        $data = $request->validate(self::rules() + ['confirm_duplicate' => ['boolean']]);
        $this->guardians->update($request->user(), $guardian, array_intersect_key($data, self::rules()), $request->boolean('confirm_duplicate'));

        return redirect("/school/parents/{$guardian->public_id}")->with('success', 'Parent saved.');
    }

    public function destroy(Request $request, Guardian $guardian): RedirectResponse
    {
        $this->guardians->delete($request->user(), $guardian);

        return redirect('/school/parents')->with('success', 'Parent record deleted.');
    }

    private function search(string $search)
    {
        $like = '%'.addcslashes($search, '%_\\').'%';

        return Guardian::query()
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like)
                ->orWhere('phone', 'like', $like)->orWhere('alternative_phone', 'like', $like)->orWhere('email', 'like', $like)))
            ->orderBy('last_name')->orderBy('first_name');
    }

    /**
     * @return array<string, mixed>
     */
    private function fields(Guardian $guardian): array
    {
        return [
            'firstName' => $guardian->first_name,
            'middleName' => $guardian->middle_name,
            'lastName' => $guardian->last_name,
            'gender' => $guardian->gender?->value,
            'phone' => $guardian->phone,
            'alternativePhone' => $guardian->alternative_phone,
            'email' => $guardian->email,
            'addressLine' => $guardian->address_line,
            'city' => $guardian->city,
            'occupation' => $guardian->occupation,
            'preferredContactMethod' => $guardian->preferred_contact_method?->value,
            'notes' => $guardian->notes,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function options(): array
    {
        return ['genders' => Gender::options(), 'contactMethods' => ContactMethod::options()];
    }
}

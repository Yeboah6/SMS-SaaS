<?php

namespace App\Http\Controllers\School\Academic;

use App\Enums\EducationLevel;
use App\Enums\People\RecordStatus;
use App\Enums\People\SubjectCategory;
use App\Http\Controllers\Controller;
use App\Models\Academic\SchoolClass;
use App\Models\Academic\Subject;
use App\Services\Academic\SubjectService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SubjectController extends Controller
{
    public function __construct(private readonly SubjectService $subjects) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', Rule::in(SubjectCategory::values())],
            'status' => ['nullable', Rule::in(RecordStatus::values())],
        ]);
        $like = '%'.addcslashes(trim((string) ($filters['search'] ?? '')), '%_\\').'%';

        $subjects = Subject::query()->withCount('classes')
            ->when($filters['search'] ?? null, fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('code', 'like', $like)))
            ->when($filters['category'] ?? null, fn ($q, $category) => $q->where('category', $category))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->orderBy('name')->get();

        return Inertia::render('school/subjects/index', [
            'subjects' => $subjects->map(fn (Subject $s) => $this->row($s) + ['classes' => $s->classes_count])->all(),
            'filters' => ['search' => $filters['search'] ?? '', 'category' => $filters['category'] ?? '', 'status' => $filters['status'] ?? ''],
            'options' => $this->options(),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('school/subjects/create', ['options' => $this->options()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $subject = $this->subjects->create($request->user(), $this->validated($request));

        return redirect("/school/subjects/{$subject->public_id}")->with('success', "{$subject->name} created.");
    }

    public function show(Subject $subject): Response
    {
        $subject->load('classes');

        return Inertia::render('school/subjects/show', [
            'subject' => $this->row($subject) + [
                'classes' => $subject->classes->map(fn (SchoolClass $c) => ['id' => $c->public_id, 'name' => $c->name, 'compulsory' => (bool) $c->pivot->is_compulsory])->all(),
            ],
        ]);
    }

    public function edit(Subject $subject): Response
    {
        return Inertia::render('school/subjects/edit', ['subject' => $this->row($subject), 'options' => $this->options()]);
    }

    public function update(Request $request, Subject $subject): RedirectResponse
    {
        $this->subjects->update($request->user(), $subject, $this->validated($request));

        return redirect("/school/subjects/{$subject->public_id}")->with('success', 'Subject saved.');
    }

    public function destroy(Request $request, Subject $subject): RedirectResponse
    {
        $this->subjects->delete($request->user(), $subject);

        return redirect('/school/subjects')->with('success', 'Subject deleted.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9][A-Za-z0-9 _-]*$/'],
            'description' => ['nullable', 'string', 'max:500'],
            'category' => ['required', Rule::in(SubjectCategory::values())],
            'subject_group' => ['nullable', 'string', 'max:60'],
            'education_levels' => ['nullable', 'array'],
            'education_levels.*' => [Rule::in(array_map(fn (EducationLevel $l) => $l->value, EducationLevel::cases()))],
            'status' => ['required', Rule::in(RecordStatus::values())],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Subject $subject): array
    {
        return [
            'id' => $subject->public_id,
            'name' => $subject->name,
            'code' => $subject->code,
            'description' => $subject->description,
            'category' => $subject->category->value,
            'categoryLabel' => $subject->category->label(),
            'subjectGroup' => $subject->subject_group,
            'educationLevels' => $subject->education_levels ?? [],
            'status' => $subject->status->value,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function options(): array
    {
        return [
            'categories' => SubjectCategory::options(),
            'statuses' => RecordStatus::options(),
            'educationLevels' => array_map(fn (EducationLevel $l) => ['value' => $l->value, 'label' => $l->label()], EducationLevel::cases()),
        ];
    }
}

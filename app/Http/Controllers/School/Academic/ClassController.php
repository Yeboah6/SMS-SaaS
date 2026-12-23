<?php

namespace App\Http\Controllers\School\Academic;

use App\Enums\EducationLevel;
use App\Enums\People\EmploymentStatus;
use App\Enums\People\EnrolmentStatus;
use App\Enums\People\RecordStatus;
use App\Http\Controllers\Controller;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Academic\Subject;
use App\Models\People\StaffMember;
use App\Models\People\StudentEnrolment;
use App\Services\Academic\ClassService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ClassController extends Controller
{
    public function __construct(private readonly ClassService $classes) {}

    public function index(): Response
    {
        $counts = StudentEnrolment::query()->where('status', EnrolmentStatus::Active->value)
            ->selectRaw('school_class_id, COUNT(*) as total')->groupBy('school_class_id')->pluck('total', 'school_class_id');

        return Inertia::render('school/classes/index', [
            'classes' => SchoolClass::query()->with(['classTeacher:id,first_name,last_name', 'streams'])->withCount('subjects')->orderBy('level')->orderBy('name')->get()
                ->map(fn (SchoolClass $c) => $this->row($c) + ['students' => (int) ($counts[$c->getKey()] ?? 0)])->all(),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('school/classes/create', ['options' => $this->options()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $class = $this->classes->create($request->user(), $this->validated($request));

        return redirect("/school/classes/{$class->public_id}")->with('success', "{$class->name} created.");
    }

    public function show(SchoolClass $class): Response
    {
        $class->load(['classTeacher', 'streams.classTeacher', 'subjects']);
        $active = StudentEnrolment::query()->active()->where('school_class_id', $class->getKey());

        return Inertia::render('school/classes/show', [
            'schoolClass' => $this->row($class) + [
                'filterId' => (string) $class->getKey(),
                'description' => $class->description,
                'students' => (clone $active)->count(),
                'streams' => $class->streams->map(fn (ClassStream $s) => [
                    'id' => $s->getKey(),
                    'name' => $s->name,
                    'capacity' => $s->capacity,
                    'status' => $s->status->value,
                    'classTeacherId' => $s->class_teacher_id ? (string) $s->class_teacher_id : '',
                    'classTeacher' => $s->classTeacher?->full_name,
                    'students' => (clone $active)->where('class_stream_id', $s->getKey())->count(),
                ])->all(),
                'subjects' => $class->subjects->map(fn (Subject $s) => ['id' => (string) $s->getKey(), 'name' => $s->name, 'code' => $s->code, 'compulsory' => (bool) $s->pivot->is_compulsory])->all(),
            ],
            'options' => $this->options() + [
                'subjects' => Subject::query()->where('status', RecordStatus::Active->value)->orderBy('name')->get(['id', 'name', 'code'])
                    ->map(fn (Subject $s) => ['value' => (string) $s->getKey(), 'label' => "{$s->name} ({$s->code})"])->all(),
            ],
        ]);
    }

    public function edit(SchoolClass $class): Response
    {
        return Inertia::render('school/classes/edit', ['schoolClass' => $this->row($class) + ['description' => $class->description], 'options' => $this->options()]);
    }

    public function update(Request $request, SchoolClass $class): RedirectResponse
    {
        $this->classes->update($request->user(), $class, $this->validated($request));

        return redirect("/school/classes/{$class->public_id}")->with('success', 'Class saved.');
    }

    public function destroy(Request $request, SchoolClass $class): RedirectResponse
    {
        $this->classes->delete($request->user(), $class);

        return redirect('/school/classes')->with('success', 'Class deleted.');
    }

    public function storeStream(Request $request, SchoolClass $class): RedirectResponse
    {
        $this->classes->saveStream($request->user(), $class, $this->streamData($request));

        return back()->with('success', 'Stream added.');
    }

    public function updateStream(Request $request, SchoolClass $class, ClassStream $stream): RedirectResponse
    {
        $this->classes->saveStream($request->user(), $class, $this->streamData($request), $stream);

        return back()->with('success', 'Stream saved.');
    }

    public function destroyStream(Request $request, SchoolClass $class, ClassStream $stream): RedirectResponse
    {
        $this->classes->deleteStream($request->user(), $class, $stream);

        return back()->with('success', 'Stream deleted.');
    }

    public function subjects(Request $request, SchoolClass $class): RedirectResponse
    {
        $data = $request->validate([
            'subjects' => ['present', 'array', 'max:60'],
            'subjects.*.subject_id' => ['required', 'integer', 'distinct'],
            'subjects.*.is_compulsory' => ['boolean'],
        ]);

        $this->classes->syncSubjects($request->user(), $class, $data['subjects']);

        return back()->with('success', 'Subjects saved.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9][A-Za-z0-9 _-]*$/'],
            'level' => ['required', 'integer', 'between:1,30'],
            'education_level' => ['nullable', Rule::in(array_map(fn ($c) => $c->value, EducationLevel::cases()))],
            'description' => ['nullable', 'string', 'max:500'],
            'capacity' => ['nullable', 'integer', 'between:1,1000'],
            'status' => ['required', Rule::in(RecordStatus::values())],
            'class_teacher_id' => ['nullable', 'integer'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function streamData(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:40'],
            'capacity' => ['nullable', 'integer', 'between:1,1000'],
            'status' => ['required', Rule::in(RecordStatus::values())],
            'class_teacher_id' => ['nullable', 'integer'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(SchoolClass $class): array
    {
        return [
            'id' => $class->public_id,
            'name' => $class->name,
            'code' => $class->code,
            'level' => $class->level,
            'educationLevel' => $class->education_level?->value,
            'capacity' => $class->capacity,
            'status' => $class->status->value,
            'classTeacherId' => $class->class_teacher_id ? (string) $class->class_teacher_id : '',
            'classTeacher' => $class->classTeacher ? trim("{$class->classTeacher->first_name} {$class->classTeacher->last_name}") : null,
            'streamNames' => $class->relationLoaded('streams') ? $class->streams->pluck('name')->all() : [],
            'subjectCount' => $class->subjects_count ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function options(): array
    {
        return [
            'teachers' => StaffMember::query()->teachers()->where('employment_status', EmploymentStatus::Active->value)->orderBy('last_name')->get(['id', 'first_name', 'last_name'])
                ->map(fn (StaffMember $t) => ['value' => (string) $t->getKey(), 'label' => trim("{$t->first_name} {$t->last_name}")])->all(),
            'educationLevels' => array_map(fn (EducationLevel $c) => ['value' => $c->value, 'label' => $c->label()], EducationLevel::cases()),
            'statuses' => RecordStatus::options(),
        ];
    }
}

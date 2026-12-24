<?php

namespace App\Http\Controllers\School\Examinations;

use App\Enums\Academic\ExaminationStatus;
use App\Enums\Academic\PaperMarksStatus;
use App\Enums\People\RecordStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsAcademics;
use App\Models\Academic\GradingSystem;
use App\Models\Examinations\AssessmentComponent;
use App\Models\Examinations\Examination;
use App\Models\Examinations\ExaminationPaper;
use App\Models\Examinations\ExaminationType;
use App\Services\Examinations\ExaminationService;
use App\Services\Examinations\MarksService;
use App\Services\Examinations\ResultPublicationService;
use App\Services\Examinations\ResultsQuery;
use App\Support\PaginatedProps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Examinations: list, set up (type, term, grading system, weighted components), schedule papers, open marks entry and
 * follow progress. Draft examinations are only visible to those who manage examinations; everyone else sees the papers
 * they may enter or view.
 */
class ExaminationController extends Controller
{
    use PresentsAcademics;

    public function __construct(private readonly ExaminationService $examinations) {}

    public function index(Request $request, ResultsQuery $results): Response
    {
        $filters = $request->validate([
            'term' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:'.implode(',', ExaminationStatus::values())],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $user = $request->user();
        $manages = $user->hasPermissionTo(Permission::ExaminationsManage->value);

        $examinations = Examination::query()
            ->when(! $manages, fn ($q) => $q->where('status', '!=', ExaminationStatus::Draft->value))
            ->when($filters['term'] ?? null, fn ($q, $id) => $q->where('academic_term_id', $id))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->with(['type:id,name', 'term:id,name', 'academicYear:id,name'])
            ->withCount(['papers', 'papers as submitted_count' => fn ($q) => $q->where('marks_status', PaperMarksStatus::Submitted->value)])
            ->orderByDesc('starts_on')->orderBy('name')
            ->paginate(20)->withQueryString();

        return Inertia::render('school/examinations/index', [
            'examinations' => PaginatedProps::from($examinations, fn (Examination $e) => [
                'id' => $e->public_id,
                'name' => $e->name,
                'type' => $e->type?->name,
                'term' => $e->term?->name.' · '.$e->academicYear?->name,
                'startsOn' => $e->starts_on->toDateString(),
                'endsOn' => $e->ends_on->toDateString(),
                'status' => $e->status->value,
                'statusLabel' => $e->status->label(),
                'papers' => $e->papers_count,
                'submitted' => $e->submitted_count,
            ]),
            'filters' => ['term' => (string) ($filters['term'] ?? ''), 'status' => $filters['status'] ?? ''],
            'years' => $this->yearOptions(),
            'statuses' => array_map(fn (ExaminationStatus $s) => ['value' => $s->value, 'label' => $s->label()], ExaminationStatus::cases()),
            'can' => ['manage' => $manages],
        ]);
    }

    public function create(Request $request): Response
    {
        $term = $this->currentTerm();

        return Inertia::render('school/examinations/create', $this->formOptions() + [
            'defaults' => [
                'academic_term_id' => $term ? (string) $term->getKey() : '',
                'grading_system_id' => (string) (GradingSystem::query()->where('is_default', true)->value('id') ?? ''),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $examination = $this->examinations->create($request->user(), $request->validate(ExaminationService::rules()));

        return redirect("/school/examinations/{$examination->public_id}")->with('success', "{$examination->name} created. Schedule its papers next.");
    }

    public function show(Request $request, Examination $examination, MarksService $marks, ResultPublicationService $publications, ResultsQuery $results): Response
    {
        $user = $request->user();
        $manages = $user->hasPermissionTo(Permission::ExaminationsManage->value);
        abort_if($examination->status === ExaminationStatus::Draft && ! $manages, 404);

        $examination->load(['type:id,name', 'term:id,name,start_date,end_date', 'academicYear:id,name', 'gradingSystem:id,name', 'creator:id,name']);
        $components = AssessmentComponent::query()->where('examination_id', $examination->getKey())->orderBy('sort_order')->get();
        $papers = ExaminationPaper::query()->where('examination_id', $examination->getKey())
            ->with(['schoolClass:id,name,level', 'stream:id,name', 'subject:id,name', 'marksTeacher:id,first_name,middle_name,last_name', 'submitter:id,name'])
            ->get()
            ->sortBy(fn (ExaminationPaper $p) => [$p->schoolClass?->level, $p->schoolClass?->name, $p->stream?->name, $p->subject?->name])
            ->values();
        $papers->each(fn (ExaminationPaper $p) => $p->setRelation('examination', $examination));
        $visible = $papers->filter(fn (ExaminationPaper $p) => $marks->canView($user, $p))->values();
        $progress = $visible->isEmpty() ? [] : $marks->progress($examination, $visible);
        $publication = $results->publication($examination);

        return Inertia::render('school/examinations/show', [
            'examination' => $this->present($examination) + [
                'createdBy' => $examination->creator?->name,
                'components' => $components->map(fn (AssessmentComponent $c) => ['name' => $c->name, 'maxScore' => (string) $c->max_score, 'weight' => (string) $c->weight])->all(),
                'publication' => $publication ? [
                    'version' => $publication->version,
                    'publishedAt' => $publication->published_at?->toIso8601String(),
                    'incomplete' => $publication->incomplete,
                    'overrideReason' => $publication->override_reason,
                ] : null,
            ],
            'papers' => $visible->map(fn (ExaminationPaper $p) => [
                'id' => $p->public_id,
                'class' => $p->schoolClass?->name,
                'classId' => (string) $p->school_class_id,
                'stream' => $p->stream?->name,
                'streamId' => $p->class_stream_id ? (string) $p->class_stream_id : '',
                'subject' => $p->subject?->name,
                'subjectId' => (string) $p->subject_id,
                'date' => $p->paper_date?->toDateString(),
                'startsAt' => $p->startTime(),
                'endsAt' => $p->endTime(),
                'venue' => $p->venue,
                'marksTeacher' => $p->marksTeacher?->full_name,
                'marksTeacherId' => $p->marks_teacher_id ? (string) $p->marks_teacher_id : '',
                'marksStatus' => $p->marks_status->value,
                'submittedBy' => $p->submitter?->name,
                'progress' => $progress[$p->getKey()] ?? ['expected' => 0, 'entered' => 0],
                'canEnter' => $marks->canEnter($user, $p),
            ])->all(),
            'hiddenPapers' => $papers->count() - $visible->count(),
            'options' => $manages ? [
                'classes' => $this->classOptions(),
                'classSubjects' => $this->classSubjects(),
                'teachers' => $this->teacherOptions(),
            ] : null,
            'can' => [
                'manage' => $manages,
                'preview' => $publications->canPreview($user),
                'publish' => $user->hasPermissionTo(Permission::ResultsPublish->value),
                'viewResults' => $user->hasPermissionTo(Permission::ResultsView->value) || $user->hasPermissionTo(Permission::ResultsPublish->value),
            ],
        ]);
    }

    public function edit(Examination $examination): Response
    {
        $examination->load(['term:id,name']);
        $components = AssessmentComponent::query()->where('examination_id', $examination->getKey())->orderBy('sort_order')->get();

        return Inertia::render('school/examinations/edit', $this->formOptions() + [
            'examination' => $this->present($examination) + [
                'form' => [
                    'examination_type_id' => (string) $examination->examination_type_id,
                    'academic_term_id' => (string) $examination->academic_term_id,
                    'grading_system_id' => (string) $examination->grading_system_id,
                    'name' => $examination->name,
                    'description' => $examination->description ?? '',
                    'starts_on' => $examination->starts_on->toDateString(),
                    'ends_on' => $examination->ends_on->toDateString(),
                    'components' => $components->map(fn (AssessmentComponent $c) => ['name' => $c->name, 'max_score' => (string) (float) $c->max_score, 'weight' => (string) (float) $c->weight])->all(),
                ],
            ],
        ]);
    }

    public function update(Request $request, Examination $examination): RedirectResponse
    {
        $this->examinations->update($request->user(), $examination, $request->validate(ExaminationService::rules()));

        return redirect("/school/examinations/{$examination->public_id}")->with('success', 'Examination saved.');
    }

    public function destroy(Request $request, Examination $examination): RedirectResponse
    {
        $this->examinations->delete($request->user(), $examination);

        return redirect('/school/examinations')->with('success', "{$examination->name} deleted.");
    }

    public function open(Request $request, Examination $examination): RedirectResponse
    {
        $this->examinations->open($request->user(), $examination);

        return back()->with('success', 'Marks entry is open. Teachers can now enter marks.');
    }

    public function draft(Request $request, Examination $examination): RedirectResponse
    {
        $this->examinations->backToDraft($request->user(), $examination);

        return back()->with('success', 'The examination is back in draft.');
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Examination $examination): array
    {
        return [
            'id' => $examination->public_id,
            'name' => $examination->name,
            'description' => $examination->description,
            'type' => $examination->type?->name,
            'term' => $examination->term?->name,
            'year' => $examination->academicYear?->name,
            'gradingSystem' => $examination->gradingSystem?->name,
            'startsOn' => $examination->starts_on->toDateString(),
            'endsOn' => $examination->ends_on->toDateString(),
            'status' => $examination->status->value,
            'statusLabel' => $examination->status->label(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(): array
    {
        return [
            'types' => ExaminationType::query()->where('status', RecordStatus::Active->value)->orderBy('name')->get(['id', 'name'])
                ->map(fn (ExaminationType $t) => ['value' => (string) $t->getKey(), 'label' => $t->name])->values()->all(),
            'gradingSystems' => GradingSystem::query()->where('is_active', true)->orderByDesc('is_default')->orderBy('name')->get(['id', 'name', 'is_default'])
                ->map(fn (GradingSystem $g) => ['value' => (string) $g->getKey(), 'label' => $g->name.($g->is_default ? ' (default)' : '')])->values()->all(),
            'years' => $this->yearOptions(),
            'maxComponents' => ExaminationService::MAX_COMPONENTS,
        ];
    }
}

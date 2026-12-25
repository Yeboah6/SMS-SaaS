<?php

namespace App\Http\Controllers\School\Finance;

use App\Enums\Finance\FeeFrequency;
use App\Enums\Finance\FeeStructureStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsFinance;
use App\Models\Academic\SchoolClass;
use App\Models\Finance\FeeInvoiceItem;
use App\Models\Finance\FeeStructure;
use App\Models\Finance\StudentFeeAssignment;
use App\Models\People\Student;
use App\Services\Finance\FeeSetupService;
use App\Support\PaginatedProps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Fee structures: what a fee costs, for which classes and period. Drafts can be edited freely; once billed, only the
 * name, description and due dates can change (deactivate and create a new structure for a new amount).
 */
class FeeStructureController extends Controller
{
    use PresentsFinance;

    public function __construct(private readonly FeeSetupService $setup) {}

    public function index(Request $request): Response
    {
        [$filters, $values] = $this->filters($request, [
            'year' => ['nullable', 'integer'],
            'category' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(FeeStructureStatus::values())],
            'page' => ['nullable', 'integer'],
        ]);

        $structures = FeeStructure::query()->with(['category:id,name', 'academicYear:id,name', 'term:id,name', 'classes:id,name'])
            ->when($filters['year'] ?? null, fn ($q, $id) => $q->where('academic_year_id', $id))
            ->when($filters['category'] ?? null, fn ($q, $id) => $q->where('fee_category_id', $id))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('academic_year_id')->orderBy('fee_category_id')->orderBy('name')->paginate(25)->withQueryString();

        return Inertia::render('school/finance/fee-structures/index', [
            'structures' => PaginatedProps::from($structures, fn (FeeStructure $s) => $this->row($s)),
            'filters' => $values,
            'options' => ['years' => $this->yearOptions(), 'categories' => $this->feeCategoryOptions(false), 'statuses' => FeeStructureStatus::options()],
            'currency' => $this->currency(),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('school/finance/fee-structures/create', ['options' => $this->formOptions(), 'currency' => $this->currency()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $structure = $this->setup->createStructure($request->user(), $request->validate($this->setup->structureRules()));

        return redirect("/school/finance/fee-structures/{$structure->public_id}")->with('success', 'Fee structure saved as a draft. Activate it when it is ready to bill.');
    }

    public function show(Request $request, FeeStructure $structure): Response
    {
        $structure->load(['category:id,name', 'academicYear:id,name', 'term:id,name', 'classes:id,name', 'creator:id,name']);
        $assignments = $structure->is_mandatory ? null : StudentFeeAssignment::query()->where('fee_structure_id', $structure->getKey())
            ->with(['student.currentEnrolment.schoolClass:id,name', 'student.currentEnrolment.stream:id,name'])->latest('id')->limit(500)->get();

        return Inertia::render('school/finance/fee-structures/show', [
            'structure' => $this->row($structure) + [
                'description' => $structure->description,
                'dueDays' => $structure->due_days,
                'createdBy' => $structure->creator?->name,
                'activatedAt' => $structure->activated_at?->toIso8601String(),
                'deactivatedAt' => $structure->deactivated_at?->toIso8601String(),
                'billedCount' => FeeInvoiceItem::query()->where('fee_structure_id', $structure->getKey())->whereHas('invoice', fn ($q) => $q->notCancelled())->count(),
                'eligible' => $this->setup->eligibleEnrolments($structure)->count(),
            ],
            'assignments' => $assignments?->map(fn (StudentFeeAssignment $a) => $this->studentBrief($a->student) + ['assignedAt' => $a->created_at?->toIso8601String()])->all(),
            'can' => ['manage' => $request->user()->hasPermissionTo(Permission::FinanceFeeStructuresManage->value)],
        ]);
    }

    public function edit(FeeStructure $structure): Response
    {
        $structure->load(['classLinks']);

        return Inertia::render('school/finance/fee-structures/edit', [
            'structure' => [
                'id' => $structure->public_id,
                'name' => $structure->name,
                'locked' => $structure->hasBeenBilled(),
                'form' => [
                    'fee_category_id' => (string) $structure->fee_category_id,
                    'academic_year_id' => (string) $structure->academic_year_id,
                    'academic_term_id' => $structure->academic_term_id ? (string) $structure->academic_term_id : '',
                    'name' => $structure->name,
                    'description' => $structure->description ?? '',
                    'amount' => (string) $structure->amount,
                    'frequency' => $structure->frequency->value,
                    'is_mandatory' => $structure->is_mandatory,
                    'applies_to_all_classes' => $structure->applies_to_all_classes,
                    'class_ids' => $structure->classLinks->map(fn ($l) => (string) $l->school_class_id)->values()->all(),
                    'due_date' => $structure->due_date?->toDateString() ?? '',
                    'due_days' => $structure->due_days === null ? '' : (string) $structure->due_days,
                ],
            ],
            'options' => $this->formOptions(),
            'currency' => $this->currency(),
        ]);
    }

    public function update(Request $request, FeeStructure $structure): RedirectResponse
    {
        $this->setup->updateStructure($request->user(), $structure, $request->validate($this->setup->structureRules()));

        return redirect("/school/finance/fee-structures/{$structure->public_id}")->with('success', 'Fee structure saved.');
    }

    public function destroy(Request $request, FeeStructure $structure): RedirectResponse
    {
        $this->setup->delete($request->user(), $structure);

        return redirect('/school/finance/fee-structures')->with('success', 'Draft fee structure deleted.');
    }

    public function activate(Request $request, FeeStructure $structure): RedirectResponse
    {
        $this->setup->activate($request->user(), $structure);

        return back()->with('success', 'Fee structure activated. It will be included when invoices are generated.');
    }

    public function deactivate(Request $request, FeeStructure $structure): RedirectResponse
    {
        $this->setup->deactivate($request->user(), $structure);

        return back()->with('success', 'Fee structure deactivated. Invoices already issued are unchanged.');
    }

    public function assign(Request $request, FeeStructure $structure): RedirectResponse
    {
        $data = $request->validate(['student_ids' => ['required', 'array', 'min:1', 'max:500'], 'student_ids.*' => ['string', 'distinct']]);
        $ids = Student::query()->whereIn('public_id', $data['student_ids'])->pluck('id')->map(fn ($id) => (int) $id)->all();

        if (count($ids) !== count($data['student_ids'])) {
            return back()->withErrors(['student_ids' => 'One of the students was not found.']);
        }

        $added = $this->setup->assignStudents($request->user(), $structure, $ids);

        return back()->with('success', $added === 1 ? '1 student added to this fee.' : "{$added} students added to this fee.");
    }

    public function unassign(Request $request, FeeStructure $structure, Student $student): RedirectResponse
    {
        $this->setup->unassignStudent($request->user(), $structure, $student);

        return back()->with('success', 'Student removed from this optional fee. Invoices already issued are unchanged.');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(FeeStructure $s): array
    {
        return [
            'id' => $s->public_id,
            'name' => $s->name,
            'category' => $s->category?->name,
            'year' => $s->academicYear?->name,
            'term' => $s->term?->name,
            'frequency' => $s->frequency->value,
            'frequencyLabel' => $s->frequency->label(),
            'mandatory' => $s->is_mandatory,
            'amount' => (string) $s->amount,
            'currency' => $s->currency,
            'allClasses' => $s->applies_to_all_classes,
            'classes' => $s->relationLoaded('classes') ? $s->classes->pluck('name')->all() : [],
            'dueDate' => $s->due_date?->toDateString(),
            'status' => $s->status->value,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(): array
    {
        return [
            'categories' => $this->feeCategoryOptions(),
            'years' => $this->yearOptions(),
            'classes' => SchoolClass::query()->orderBy('level')->orderBy('name')->get(['id', 'name'])
                ->map(fn (SchoolClass $c) => ['value' => (string) $c->getKey(), 'label' => $c->name])->all(),
            'frequencies' => FeeFrequency::options(),
        ];
    }
}

<?php

namespace App\Http\Controllers\School\Finance;

use App\Enums\Finance\ApprovalStatus;
use App\Enums\Finance\ReductionType;
use App\Enums\People\RecordStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsFinance;
use App\Models\Finance\FeeInvoiceItem;
use App\Models\Finance\Scholarship;
use App\Models\Finance\StudentScholarship;
use App\Services\Finance\ReductionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Scholarships (a named sponsor or school bursary covering a fixed amount or a percentage of fees) and the awards of a
 * scholarship to students for a year or term. Awards follow the same approval rule as discounts.
 */
class ScholarshipController extends Controller
{
    use PresentsFinance;

    public function __construct(private readonly ReductionService $reductions) {}

    public function index(Request $request): Response
    {
        $this->authorizeView($request);

        return Inertia::render('school/finance/scholarships/index', [
            'scholarships' => Scholarship::query()->with('category:id,name')
                ->withCount(['awards as approved_count' => fn ($q) => $q->where('status', ApprovalStatus::Approved->value)])
                ->withCount(['awards as pending_count' => fn ($q) => $q->where('status', ApprovalStatus::Pending->value)])
                ->orderBy('name')->get()->map(fn (Scholarship $s) => $this->row($s) + ['approved' => $s->approved_count, 'pending' => $s->pending_count])->all(),
            'currency' => $this->currency(),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('school/finance/scholarships/create', ['options' => $this->formOptions(), 'currency' => $this->currency()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $scholarship = $this->reductions->saveScholarship($request->user(), $request->validate($this->reductions->scholarshipRules()));

        return redirect("/school/finance/scholarships/{$scholarship->public_id}")->with('success', 'Scholarship created.');
    }

    public function show(Request $request, Scholarship $scholarship): Response
    {
        $this->authorizeView($request);
        $scholarship->load('category:id,name');
        $user = $request->user();
        $approver = $user->hasPermissionTo(Permission::FinanceDiscountsApprove->value);
        $awards = StudentScholarship::query()->where('scholarship_id', $scholarship->getKey())
            ->with(['student:id,public_id,first_name,middle_name,last_name,admission_number,status', 'academicYear:id,name', 'term:id,name', 'requester:id,name', 'decider:id,name'])
            ->latest('id')->get();
        $applied = FeeInvoiceItem::query()->whereIn('student_scholarship_id', $awards->modelKeys() ?: [0])->selectRaw('student_scholarship_id, COUNT(*) as applied_lines')
            ->groupBy('student_scholarship_id')->pluck('applied_lines', 'student_scholarship_id');

        return Inertia::render('school/finance/scholarships/show', [
            'scholarship' => $this->row($scholarship) + ['description' => $scholarship->description],
            'awards' => $awards->map(function (StudentScholarship $a) use ($approver, $user, $applied): array {
                // Phase 11.1: an approver who asked for the award (or changed it) cannot decide on it.
                $conflict = $a->status === ApprovalStatus::Pending && $approver ? $this->reductions->conflict($user, $a) : null;

                return [
                    'id' => $a->public_id,
                    'student' => $this->studentBrief($a->student),
                    'year' => $a->academicYear?->name,
                    'term' => $a->term?->name,
                    'reason' => $a->reason,
                    'status' => $a->status->value,
                    'requestedBy' => $a->requester?->name,
                    'decidedBy' => $a->decider?->name,
                    'decisionNote' => $a->decision_note,
                    'applied' => (int) ($applied[$a->getKey()] ?? 0),
                    'canDecide' => $a->status === ApprovalStatus::Pending && $approver && $conflict === null,
                    'independence' => $conflict,
                    'canRevoke' => $a->status === ApprovalStatus::Approved && $approver,
                ];
            })->all(),
            'years' => $this->yearOptions(),
            'can' => ['manage' => $user->hasPermissionTo(Permission::FinanceScholarshipsManage->value)],
            'currency' => $this->currency(),
        ]);
    }

    public function edit(Scholarship $scholarship): Response
    {
        return Inertia::render('school/finance/scholarships/edit', [
            'scholarship' => [
                'id' => $scholarship->public_id,
                'name' => $scholarship->name,
                'form' => [
                    'name' => $scholarship->name,
                    'sponsor' => $scholarship->sponsor ?? '',
                    'coverage_type' => $scholarship->coverage_type->value,
                    'value' => (string) $scholarship->value,
                    'fee_category_id' => $scholarship->fee_category_id ? (string) $scholarship->fee_category_id : '',
                    'description' => $scholarship->description ?? '',
                    'status' => $scholarship->status->value,
                ],
            ],
            'options' => $this->formOptions(),
            'currency' => $this->currency(),
        ]);
    }

    public function update(Request $request, Scholarship $scholarship): RedirectResponse
    {
        $this->reductions->saveScholarship($request->user(), $request->validate($this->reductions->scholarshipRules($scholarship)), $scholarship);

        return redirect("/school/finance/scholarships/{$scholarship->public_id}")->with('success', 'Scholarship saved. Changes apply to invoices generated from now on.');
    }

    public function award(Request $request, Scholarship $scholarship): RedirectResponse
    {
        $award = $this->reductions->award($request->user(), $scholarship, $request->validate(ReductionService::awardRules()));

        return back()->with('success', 'Award recorded. It applies once another approver approves it.');
    }

    public function approve(Request $request, StudentScholarship $award): RedirectResponse
    {
        $this->reductions->approve($request->user(), $award, $request->validate(['note' => ['nullable', 'string', 'max:500']])['note'] ?? null);

        return back()->with('success', 'Award approved. It applies to invoices generated from now on.');
    }

    public function reject(Request $request, StudentScholarship $award): RedirectResponse
    {
        $this->reductions->reject($request->user(), $award, $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']])['note']);

        return back()->with('success', 'Award rejected.');
    }

    public function revoke(Request $request, StudentScholarship $award): RedirectResponse
    {
        $this->reductions->revoke($request->user(), $award, $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']])['note']);

        return back()->with('success', 'Award revoked. Invoices already issued are unchanged.');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Scholarship $s): array
    {
        return [
            'id' => $s->public_id,
            'name' => $s->name,
            'sponsor' => $s->sponsor,
            'type' => $s->coverage_type->value,
            'value' => (string) $s->value,
            'category' => $s->category?->name,
            'status' => $s->status->value,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(): array
    {
        return ['types' => ReductionType::options(), 'categories' => $this->feeCategoryOptions(), 'statuses' => RecordStatus::options()];
    }

    /** Seeing scholarships needs the permission to record them or to decide on them. */
    private function authorizeView(Request $request): void
    {
        $user = $request->user();
        abort_unless($user->hasPermissionTo(Permission::FinanceScholarshipsManage->value) || $user->hasPermissionTo(Permission::FinanceDiscountsApprove->value), 403);
    }
}

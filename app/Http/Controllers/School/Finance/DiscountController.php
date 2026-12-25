<?php

namespace App\Http\Controllers\School\Finance;

use App\Enums\Finance\ApprovalStatus;
use App\Enums\Finance\ReductionType;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsFinance;
use App\Models\Academic\SchoolClass;
use App\Models\Finance\Discount;
use App\Models\Finance\FeeInvoiceItem;
use App\Services\Finance\ReductionService;
use App\Support\PaginatedProps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Discounts for a student or a whole class, fixed or a percentage, for a year or one term. A discount applies only
 * once approved by someone holding finance.discounts.approve other than the person who asked for it (an approver's
 * own discounts are approved when recorded), and only to invoices generated after approval.
 */
class DiscountController extends Controller
{
    use PresentsFinance;

    public function __construct(private readonly ReductionService $reductions) {}

    public function index(Request $request): Response
    {
        $this->authorizeView($request);
        [$filters, $values] = $this->filters($request, [
            'status' => ['nullable', Rule::in(ApprovalStatus::values())],
            'year' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer'],
        ]);

        $discounts = Discount::query()->with(['student:id,public_id,first_name,middle_name,last_name,admission_number,status', 'schoolClass:id,name', 'category:id,name', 'academicYear:id,name', 'term:id,name', 'requester:id,name'])
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['year'] ?? null, fn ($q, $id) => $q->where('academic_year_id', $id))
            ->latest('id')->paginate(25)->withQueryString();

        return Inertia::render('school/finance/discounts/index', [
            'discounts' => PaginatedProps::from($discounts, fn (Discount $d) => $this->row($d)),
            'filters' => $values,
            'options' => ['statuses' => ApprovalStatus::options(), 'years' => $this->yearOptions()],
            'currency' => $this->currency(),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('school/finance/discounts/create', ['options' => $this->formOptions(), 'currency' => $this->currency()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $discount = $this->reductions->createDiscount($request->user(), $request->validate(ReductionService::discountRules()));

        return redirect("/school/finance/discounts/{$discount->public_id}")->with('success', 'Discount recorded. It applies once another approver approves it.');
    }

    public function show(Request $request, Discount $discount): Response
    {
        $this->authorizeView($request);
        $discount->load(['student:id,public_id,first_name,middle_name,last_name,admission_number,status', 'schoolClass:id,name', 'category:id,name', 'academicYear:id,name', 'term:id,name', 'requester:id,name', 'decider:id,name']);
        $user = $request->user();
        $approver = $user->hasPermissionTo(Permission::FinanceDiscountsApprove->value);
        $pending = $discount->status === ApprovalStatus::Pending;
        $conflict = $pending && $approver ? $this->reductions->conflict($user, $discount) : null;

        return Inertia::render('school/finance/discounts/show', [
            'discount' => $this->row($discount) + [
                'reason' => $discount->reason,
                'decidedBy' => $discount->decider?->name,
                'decidedAt' => $discount->decided_at?->toIso8601String(),
                'decisionNote' => $discount->decision_note,
                'requestedAt' => $discount->created_at?->toIso8601String(),
                'applied' => FeeInvoiceItem::query()->where('discount_id', $discount->getKey())->count(),
            ],
            'can' => [
                'edit' => $discount->status === ApprovalStatus::Pending && $user->hasPermissionTo(Permission::FinanceDiscountsManage->value),
                'decide' => $pending && $approver && $conflict === null,
                'revoke' => $discount->status === ApprovalStatus::Approved && $approver,
            ],
            // Phase 11.1: why this approver cannot decide (they asked for it or changed it), shown on the page.
            'independence' => $conflict,
        ]);
    }

    public function edit(Discount $discount): Response
    {
        abort_unless($discount->status === ApprovalStatus::Pending, 404);
        $discount->load('student:id,public_id,first_name,middle_name,last_name,admission_number,status');

        return Inertia::render('school/finance/discounts/edit', [
            'discount' => [
                'id' => $discount->public_id,
                'name' => $discount->name,
                'student' => $this->studentBrief($discount->student),
                'form' => [
                    'name' => $discount->name,
                    'discount_type' => $discount->discount_type->value,
                    'value' => (string) $discount->value,
                    'target' => $discount->student_id ? 'student' : 'class',
                    'student_id' => $discount->student?->public_id ?? '',
                    'school_class_id' => $discount->school_class_id ? (string) $discount->school_class_id : '',
                    'fee_category_id' => $discount->fee_category_id ? (string) $discount->fee_category_id : '',
                    'academic_year_id' => (string) $discount->academic_year_id,
                    'academic_term_id' => $discount->academic_term_id ? (string) $discount->academic_term_id : '',
                    'reason' => $discount->reason,
                ],
            ],
            'options' => $this->formOptions(),
            'currency' => $this->currency(),
        ]);
    }

    public function update(Request $request, Discount $discount): RedirectResponse
    {
        $this->reductions->updateDiscount($request->user(), $discount, $request->validate(ReductionService::discountRules()));

        return redirect("/school/finance/discounts/{$discount->public_id}")->with('success', 'Discount saved.');
    }

    public function approve(Request $request, Discount $discount): RedirectResponse
    {
        $this->reductions->approve($request->user(), $discount, $request->validate(['note' => ['nullable', 'string', 'max:500']])['note'] ?? null);

        return back()->with('success', 'Discount approved. It applies to invoices generated from now on.');
    }

    public function reject(Request $request, Discount $discount): RedirectResponse
    {
        $this->reductions->reject($request->user(), $discount, $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']])['note']);

        return back()->with('success', 'Discount rejected.');
    }

    public function revoke(Request $request, Discount $discount): RedirectResponse
    {
        $this->reductions->revoke($request->user(), $discount, $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']])['note']);

        return back()->with('success', 'Discount revoked. Invoices already issued are unchanged.');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Discount $d): array
    {
        return [
            'id' => $d->public_id,
            'name' => $d->name,
            'type' => $d->discount_type->value,
            'value' => (string) $d->value,
            'student' => $this->studentBrief($d->student),
            'class' => $d->schoolClass?->name,
            'category' => $d->category?->name,
            'year' => $d->academicYear?->name,
            'term' => $d->term?->name,
            'status' => $d->status->value,
            'requestedBy' => $d->requester?->name,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(): array
    {
        return [
            'types' => ReductionType::options(),
            'years' => $this->yearOptions(),
            'categories' => $this->feeCategoryOptions(),
            'classes' => SchoolClass::query()->orderBy('level')->orderBy('name')->get(['id', 'name'])->map(fn (SchoolClass $c) => ['value' => (string) $c->getKey(), 'label' => $c->name])->all(),
        ];
    }

    /** Seeing discounts needs the permission to record them or to decide on them. */
    private function authorizeView(Request $request): void
    {
        $user = $request->user();
        abort_unless($user->hasPermissionTo(Permission::FinanceDiscountsManage->value) || $user->hasPermissionTo(Permission::FinanceDiscountsApprove->value), 403);
    }
}

<?php

namespace App\Http\Controllers\School\Finance;

use App\Enums\Finance\ApprovalStatus;
use App\Enums\People\StudentStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsFinance;
use App\Models\Finance\Discount;
use App\Models\Finance\FeeInvoice;
use App\Models\Finance\FeePayment;
use App\Models\Finance\StudentScholarship;
use App\Models\Inventory\InventorySale;
use App\Models\People\Student;
use App\Services\Communication\PortalRecipients;
use App\Services\Finance\FinanceDocuments;
use App\Services\Finance\StudentAccountService;
use App\Support\Money;
use App\Support\PaginatedProps;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Student financial accounts. The account is the student's invoices, payments, refunds, reductions and purchases,
 * so it follows the student through class changes, transfers and leaving the school; nothing is stored separately.
 */
class StudentAccountController extends Controller
{
    use PresentsFinance;

    public function __construct(private readonly StudentAccountService $accounts) {}

    public function index(Request $request): Response
    {
        [$filters, $values] = $this->filters($request, [
            'search' => ['nullable', 'string', 'max:100'],
            'class' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(StudentStatus::values())],
            'balance' => ['nullable', 'in:owing,overdue,clear'],
            'page' => ['nullable', 'integer'],
        ]);
        $like = ($filters['search'] ?? null) ? '%'.addcslashes($filters['search'], '%_\\').'%' : null;
        $currency = $this->currency();
        $open = FeeInvoice::query()->open()->whereColumn('amount_paid', '<', 'total');
        $balances = (clone $open)->selectRaw('student_id, SUM(total - amount_paid) as balance')->groupBy('student_id');
        $overdue = (clone $open)->where('due_date', '<', now()->toDateString())->selectRaw('student_id, SUM(total - amount_paid) as overdue')->groupBy('student_id');

        $students = Student::query()->select('students.*')
            ->leftJoinSub($balances, 'b', 'b.student_id', '=', 'students.id')->leftJoinSub($overdue, 'o', 'o.student_id', '=', 'students.id')
            ->addSelect([DB::raw('COALESCE(b.balance, 0) as balance'), DB::raw('COALESCE(o.overdue, 0) as overdue')])
            ->with(['currentEnrolment.schoolClass:id,name', 'currentEnrolment.stream:id,name'])
            ->when($like, fn ($q) => $q->where(fn ($w) => $w->where('admission_number', 'like', $like)->orWhere('first_name', 'like', $like)->orWhere('last_name', 'like', $like)))
            ->when($filters['class'] ?? null, fn ($q, $id) => $q->whereHas('currentEnrolment', fn ($e) => $e->where('school_class_id', $id)))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('students.status', $s))
            ->when(($filters['balance'] ?? null) === 'owing', fn ($q) => $q->where('b.balance', '>', 0))
            ->when(($filters['balance'] ?? null) === 'overdue', fn ($q) => $q->where('o.overdue', '>', 0))
            ->when(($filters['balance'] ?? null) === 'clear', fn ($q) => $q->whereNull('b.balance'))
            ->orderBy('last_name')->orderBy('first_name')->paginate(25)->withQueryString();

        return Inertia::render('school/finance/accounts/index', [
            'students' => PaginatedProps::from($students, fn (Student $s) => $this->studentBrief($s) + [
                'balance' => Money::of((string) $s->getAttribute('balance'), $currency)->amount(),
                'overdue' => Money::of((string) $s->getAttribute('overdue'), $currency)->amount(),
            ]),
            'filters' => $values,
            'options' => ['classes' => $this->classOptions(), 'statuses' => StudentStatus::options()],
            'currency' => $currency,
        ]);
    }

    public function show(Request $request, Student $student): Response
    {
        $dates = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $student->load(['currentEnrolment.schoolClass:id,name', 'currentEnrolment.stream:id,name']);

        return Inertia::render('school/finance/accounts/show', [
            'student' => $this->studentBrief($student),
            // Phase 12: fee reminders go to guardians with portal accounts that receive financial messages.
            'reminder' => $request->user()->can(Permission::FinanceInvoicesManage->value) ? [
                'recipients' => app(PortalRecipients::class)->guardians($student, 'receives_financial')->count(),
            ] : null,
            'summary' => $this->accounts->summary($student),
            'statement' => $this->accounts->statement($student, $dates['from'] ?? null, $dates['to'] ?? null),
            'period' => ['from' => $dates['from'] ?? '', 'to' => $dates['to'] ?? ''],
            'invoices' => FeeInvoice::query()->where('student_id', $student->getKey())->with(['schoolClass:id,name', 'stream:id,name', 'term:id,name', 'academicYear:id,name'])
                ->orderByDesc('issue_date')->orderByDesc('id')->get()->map(fn (FeeInvoice $i) => $this->invoiceRow($i->setRelation('student', $student)))->all(),
            'payments' => FeePayment::query()->where('student_id', $student->getKey())->with('method:id,name')->orderByDesc('payment_date')->orderByDesc('id')->get()
                ->map(fn (FeePayment $p) => [
                    'id' => $p->public_id, 'receipt' => $p->receipt_number, 'date' => $p->payment_date->toDateString(), 'amount' => (string) $p->amount,
                    'refunded' => (string) $p->refunded_amount, 'method' => $p->method?->name ?? $p->method_type->label(), 'status' => $p->status->value,
                ])->all(),
            'reductions' => [
                ...Discount::query()->where('student_id', $student->getKey())->with(['academicYear:id,name', 'term:id,name'])->latest('id')->get()
                    ->map(fn (Discount $d) => ['id' => $d->public_id, 'type' => 'discount', 'name' => $d->name, 'value' => $this->reductionValue($d->discount_type->value, (string) $d->value),
                        'period' => trim(($d->term?->name ?? 'Whole year').' · '.($d->academicYear?->name ?? '')), 'status' => $d->status->value, 'link' => "/school/finance/discounts/{$d->public_id}"])->all(),
                ...StudentScholarship::query()->where('student_id', $student->getKey())->with(['scholarship', 'academicYear:id,name', 'term:id,name'])->latest('id')->get()
                    ->map(fn (StudentScholarship $a) => ['id' => $a->public_id, 'type' => 'scholarship', 'name' => $a->scholarship?->name,
                        'value' => $a->scholarship ? $this->reductionValue($a->scholarship->coverage_type->value, (string) $a->scholarship->value) : null,
                        'period' => trim(($a->term?->name ?? 'Whole year').' · '.($a->academicYear?->name ?? '')), 'status' => $a->status->value,
                        'link' => $a->scholarship ? "/school/finance/scholarships/{$a->scholarship->public_id}" : null])->all(),
            ],
            'purchases' => InventorySale::query()->where('student_id', $student->getKey())->withSum('items as units', 'quantity')->orderByDesc('sale_date')->orderByDesc('id')->get()
                ->map(fn (InventorySale $s) => ['id' => $s->public_id, 'reference' => $s->reference, 'date' => $s->sale_date->toDateString(), 'units' => (int) $s->units,
                    'total' => (string) $s->total, 'status' => $s->status->value])->all(),
            'approvalStatuses' => ApprovalStatus::options(),
        ]);
    }

    public function statement(Request $request, Student $student, FinanceDocuments $documents): HttpResponse
    {
        $dates = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from']]);

        return response($documents->statement($student, $dates['from'] ?? null, $dates['to'] ?? null), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="statement-'.$student->admission_number.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function reductionValue(string $type, string $value): string
    {
        return $type === 'percentage' ? rtrim(rtrim($value, '0'), '.').'%' : $this->currency().' '.$value;
    }
}

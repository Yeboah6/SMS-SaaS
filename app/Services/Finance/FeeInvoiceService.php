<?php

namespace App\Services\Finance;

use App\Enums\Finance\FeeFrequency;
use App\Enums\Finance\FeeInvoiceItemKind;
use App\Enums\Finance\FeeInvoiceKind;
use App\Enums\Finance\FeeInvoiceStatus;
use App\Enums\Finance\FeeStructureStatus;
use App\Enums\People\EnrolmentStatus;
use App\Enums\Permission;
use App\Models\Academic\AcademicTerm;
use App\Models\Finance\FeeCategory;
use App\Models\Finance\FeeInvoice;
use App\Models\Finance\FeeInvoiceItem;
use App\Models\Finance\FeeStructure;
use App\Models\Finance\StudentFeeAssignment;
use App\Models\People\Student;
use App\Models\People\StudentEnrolment;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Student invoices. Generation bills each eligible student once per fee structure and billing period: every fee line
 * carries a billing key (student, structure, period) that is unique while its invoice is not cancelled, so running the
 * generation twice, or at the same time from two screens, never bills anyone twice. Extra charges go on an "additional"
 * invoice, which needs finance.invoices.manage and a reason. An invoice with money on it cannot be cancelled until the
 * payments are reversed or refunded.
 */
class FeeInvoiceService
{
    use AuthorizesActions;

    public function __construct(
        private readonly FinanceSettings $settings,
        private readonly ReductionService $reductions,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public static function generationRules(): array
    {
        return [
            'academic_term_id' => ['required', 'integer'],
            'class_ids' => ['array'],
            'class_ids.*' => ['integer'],
            'stream_ids' => ['array'],
            'stream_ids.*' => ['integer'],
            'student_ids' => ['array'],
            'student_ids.*' => ['string'],
            'issue_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:issue_date'],
        ];
    }

    /**
     * What a generation would bill, without writing anything.
     *
     * @param  array<string, mixed>  $params
     * @return array{term: AcademicTerm, bills: Collection<int, array<string, mixed>>, skipped: int}
     */
    public function preview(User $actor, array $params): array
    {
        $this->authorize($actor, Permission::FinanceInvoicesManage);

        return $this->plan($params);
    }

    /**
     * Bills the eligible students: one invoice per student with every fee not yet billed for the period.
     *
     * @param  array<string, mixed>  $params
     * @return array{created: Collection<int, FeeInvoice>, skipped: int}
     */
    public function generate(User $actor, array $params): array
    {
        $this->authorize($actor, Permission::FinanceInvoicesManage);
        $plan = $this->plan($params);
        $created = collect();
        $skipped = $plan['skipped'];

        foreach ($plan['bills'] as $bill) {
            try {
                $created->push(DB::transaction(fn () => $this->issue($actor, $bill, $plan['term'], $params)));
            } catch (UniqueConstraintViolationException) {
                // Billed in the meantime by another run: nothing is billed twice.
                $skipped++;
            }
        }

        $this->audit->record('finance.invoices.generated', $plan['term'], [
            'term' => $plan['term']->name,
            'created' => $created->count(),
            'skipped' => $skipped,
            'first' => $created->first()?->number,
            'last' => $created->last()?->number,
        ], null, $actor);

        return ['created' => $created, 'skipped' => $skipped];
    }

    /**
     * @return array<string, mixed>
     */
    public static function additionalRules(): array
    {
        return [
            'student_id' => ['required', 'string'],
            'academic_term_id' => ['nullable', 'integer'],
            'issue_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:issue_date'],
            'notes' => ['required', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:20'],
            'lines.*.description' => ['required', 'string', 'max:255'],
            'lines.*.fee_category_id' => ['nullable', 'integer'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:1000'],
            'lines.*.unit_amount' => ['required', 'string', FeeSetupService::AMOUNT],
        ];
    }

    /**
     * An authorised extra charge (lost book, trip, re-sit...). It is never tied to a fee structure, so it is never
     * mistaken for a second bill of a fee.
     *
     * @param  array<string, mixed>  $data
     */
    public function createAdditional(User $actor, array $data): FeeInvoice
    {
        $this->authorize($actor, Permission::FinanceInvoicesManage);
        $student = Student::query()->where('public_id', $data['student_id'])->first()
            ?? throw ValidationException::withMessages(['student_id' => 'Choose a student of this school.']);
        $term = isset($data['academic_term_id']) ? AcademicTerm::query()->whereKey($data['academic_term_id'])->first() : null;
        $currency = $this->settings->currency();
        $lines = collect($data['lines'])->map(function (array $line, int $i) use ($currency) {
            $unit = Money::of($line['unit_amount'], $currency)->round();

            if (! $unit->isPositive()) {
                throw ValidationException::withMessages(["lines.{$i}.unit_amount" => 'The amount must be more than zero.']);
            }

            $category = isset($line['fee_category_id']) && $line['fee_category_id'] !== '' ? FeeCategory::query()->whereKey($line['fee_category_id'])->first() : null;

            return [
                'kind' => FeeInvoiceItemKind::Charge, 'description' => $line['description'], 'quantity' => (int) $line['quantity'],
                'unit_amount' => $unit, 'amount' => $unit->times((int) $line['quantity']), 'fee_category_id' => $category?->getKey(),
            ];
        });

        return DB::transaction(function () use ($actor, $student, $term, $data, $lines, $currency) {
            $enrolment = $this->enrolmentOn($student, $term);
            $invoice = $this->createInvoice($actor, $student, FeeInvoiceKind::Additional, $currency, [
                'academic_year_id' => $term?->academic_year_id ?? $enrolment?->academic_year_id,
                'academic_term_id' => $term?->getKey(),
                'school_class_id' => $enrolment?->school_class_id,
                'class_stream_id' => $enrolment?->class_stream_id,
                'issue_date' => $data['issue_date'],
                'due_date' => $data['due_date'],
                'notes' => $data['notes'],
            ], $lines->all());
            $this->audit->record('finance.invoice.created', $invoice, ['number' => $invoice->number, 'kind' => 'additional', 'total' => $invoice->total], null, $actor);

            return $invoice;
        });
    }

    /**
     * The invoice behind an inventory sale (called by the sale workflow inside its transaction).
     *
     * @param  array<int, array{description: string, quantity: int, unit_amount: Money, amount: Money}>  $items
     */
    public function createSaleInvoice(User $actor, Student $student, array $items, Money $discount, string $date, string $reference): FeeInvoice
    {
        $term = AcademicTerm::query()->where('start_date', '<=', $date)->where('end_date', '>=', $date)->first();
        $enrolment = $this->enrolmentOn($student, $term);
        $lines = array_map(fn (array $item) => ['kind' => FeeInvoiceItemKind::Item] + $item, $items);

        return $this->createInvoice($actor, $student, FeeInvoiceKind::Sale, $discount->currency, [
            'academic_year_id' => $term?->academic_year_id ?? $enrolment?->academic_year_id,
            'academic_term_id' => $term?->getKey(),
            'school_class_id' => $enrolment?->school_class_id,
            'class_stream_id' => $enrolment?->class_stream_id,
            'issue_date' => $date,
            'due_date' => $date,
            'notes' => "Sale {$reference}",
        ], $lines, $discount->isPositive() ? $discount : null);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateDetails(User $actor, FeeInvoice $invoice, array $data): FeeInvoice
    {
        $this->authorize($actor, Permission::FinanceInvoicesManage);

        if (! $invoice->status->isOpen()) {
            throw ValidationException::withMessages(['due_date' => 'Only an unpaid or part-paid invoice can be changed.']);
        }

        if ($data['due_date'] < $invoice->issue_date->toDateString()) {
            throw ValidationException::withMessages(['due_date' => 'The due date cannot be before the invoice date.']);
        }

        $invoice->forceFill(['due_date' => $data['due_date'], 'notes' => $data['notes'] ?? $invoice->notes]);
        $changed = array_keys($invoice->getDirty());
        $invoice->save();
        $this->audit->record('finance.invoice.updated', $invoice, ['number' => $invoice->number, 'fields' => $changed], null, $actor);

        return $invoice;
    }

    /** Cancels an invoice with nothing paid on it. Its fees can then be billed again (for example, corrected). */
    public function cancel(User $actor, FeeInvoice $invoice, string $reason, bool $fromSale = false): FeeInvoice
    {
        if (! $fromSale) {
            $this->authorize($actor, Permission::FinanceInvoicesManage);
        }

        return DB::transaction(function () use ($actor, $invoice, $reason, $fromSale): FeeInvoice {
            $invoice = FeeInvoice::query()->whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();

            if ($invoice->kind === FeeInvoiceKind::Sale && ! $fromSale) {
                throw ValidationException::withMessages(['reason' => 'This invoice belongs to a sale. Void the sale instead.']);
            }

            if (! $invoice->status->isOpen()) {
                throw ValidationException::withMessages(['reason' => $invoice->status === FeeInvoiceStatus::Cancelled ? 'The invoice is already cancelled.' : 'A paid invoice cannot be cancelled. Reverse or refund the payment first.']);
            }

            if (Money::of($invoice->amount_paid, $invoice->currency)->isPositive()) {
                throw ValidationException::withMessages(['reason' => 'Money has been paid on this invoice. Reverse or refund those payments first.']);
            }

            $invoice->forceFill(['status' => FeeInvoiceStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => $actor->getKey(), 'cancellation_reason' => $reason])->save();
            FeeInvoiceItem::query()->where('fee_invoice_id', $invoice->getKey())->whereNotNull('billing_key')->update(['billing_key' => null]);
            $this->audit->record('finance.invoice.cancelled', $invoice, ['number' => $invoice->number, 'reason' => $reason], null, $actor);

            return $invoice;
        });
    }

    /** Sets the status from the amount paid. Call with the invoice row locked. */
    public function refreshStatus(FeeInvoice $invoice): void
    {
        if ($invoice->status === FeeInvoiceStatus::Cancelled) {
            return;
        }

        $paid = Money::of($invoice->amount_paid, $invoice->currency);
        $total = Money::of($invoice->total, $invoice->currency);
        $status = match (true) {
            $paid->isZero() => FeeInvoiceStatus::Issued,
            $paid->isLessThan($total) => FeeInvoiceStatus::PartiallyPaid,
            default => FeeInvoiceStatus::Paid,
        };
        $invoice->forceFill(['status' => $status, 'paid_at' => $status === FeeInvoiceStatus::Paid ? ($invoice->paid_at ?? now()) : null])->save();
    }

    // ---------------------------------------------------------------- planning

    /**
     * @param  array<string, mixed>  $params
     * @return array{term: AcademicTerm, bills: Collection<int, array<string, mixed>>, skipped: int}
     */
    private function plan(array $params): array
    {
        $term = AcademicTerm::query()->whereKey($params['academic_term_id'])->first()
            ?? throw ValidationException::withMessages(['academic_term_id' => 'Choose a term.']);
        $currency = $this->settings->currency();
        $structures = FeeStructure::query()->where('academic_year_id', $term->academic_year_id)->where('status', FeeStructureStatus::Active->value)
            ->where('currency', $currency)
            ->where(fn ($q) => $q->where('frequency', '!=', FeeFrequency::Termly->value)->orWhereNull('academic_term_id')->orWhere('academic_term_id', $term->getKey()))
            ->with(['classLinks', 'category'])->orderBy('fee_category_id')->orderBy('id')->get();

        $studentIds = collect($params['student_ids'] ?? [])->filter()->values();
        $enrolments = StudentEnrolment::query()->where('academic_year_id', $term->academic_year_id)->where('status', EnrolmentStatus::Active->value)
            ->when(! empty($params['class_ids']), fn ($q) => $q->whereIn('school_class_id', $params['class_ids']))
            ->when(! empty($params['stream_ids']), fn ($q) => $q->whereIn('class_stream_id', $params['stream_ids']))
            ->when($studentIds->isNotEmpty(), fn ($q) => $q->whereHas('student', fn ($s) => $s->whereIn('public_id', $studentIds)))
            ->with(['student', 'schoolClass:id,name', 'stream:id,name'])->get()
            ->filter(fn (StudentEnrolment $e) => $e->student !== null)->values();

        if ($studentIds->isNotEmpty() && $enrolments->count() !== $studentIds->unique()->count()) {
            throw ValidationException::withMessages(['student_ids' => 'Every chosen student must be actively enrolled in this academic year.']);
        }

        $optional = StudentFeeAssignment::query()->whereIn('fee_structure_id', $structures->where('is_mandatory', false)->modelKeys() ?: [0])
            ->whereIn('student_id', $enrolments->pluck('student_id'))->get()
            ->groupBy('student_id')->map(fn ($rows) => $rows->pluck('fee_structure_id')->map(fn ($id) => (int) $id)->all());

        $wanted = [];
        $candidates = [];

        foreach ($enrolments as $enrolment) {
            $lines = [];

            foreach ($structures as $structure) {
                $classes = $structure->classLinks->pluck('school_class_id')->map(fn ($id) => (int) $id);

                if (! $structure->applies_to_all_classes && ! $classes->contains((int) $enrolment->school_class_id)) {
                    continue;
                }

                if (! $structure->is_mandatory && ! in_array($structure->getKey(), $optional[$enrolment->student_id] ?? [], true)) {
                    continue;
                }

                $key = $this->billingKey((int) $enrolment->student_id, $structure, $term);
                $wanted[] = $key;
                $lines[] = ['structure' => $structure, 'key' => $key];
            }

            $candidates[] = ['enrolment' => $enrolment, 'lines' => $lines];
        }

        $billed = collect(array_chunk($wanted, 500))->flatMap(fn ($chunk) => FeeInvoiceItem::query()->whereIn('billing_key', $chunk)->pluck('billing_key'))->flip();
        $policyDays = $this->settings->policy()['default_due_days'];
        $bills = collect();
        $skipped = 0;

        foreach ($candidates as $candidate) {
            $new = array_values(array_filter($candidate['lines'], fn ($line) => ! $billed->has($line['key'])));

            if ($new === []) {
                $skipped++;

                continue;
            }

            $enrolment = $candidate['enrolment'];
            $approved = $this->reductions->approvedFor($enrolment->student, (int) $enrolment->school_class_id, $term);
            $issue = CarbonImmutable::parse($params['issue_date']);
            $due = null;
            $items = [];
            $used = [];

            foreach ($new as $line) {
                /** @var FeeStructure $structure */
                $structure = $line['structure'];
                $amount = Money::of($structure->amount, $currency);
                $lineDue = $structure->due_date !== null
                    ? CarbonImmutable::parse($structure->due_date)
                    : $issue->addDays($structure->due_days ?? $policyDays);
                $due = $due === null || $lineDue->lt($due) ? $lineDue : $due;
                $items[] = [
                    'kind' => FeeInvoiceItemKind::Fee, 'fee_structure_id' => $structure->getKey(), 'fee_category_id' => $structure->fee_category_id,
                    'description' => $structure->name, 'quantity' => 1, 'unit_amount' => $amount, 'amount' => $amount,
                    'is_mandatory' => $structure->is_mandatory, 'billing_key' => $line['key'],
                    'reductions' => $this->reductions->apply($approved, $amount, (int) $structure->fee_category_id, $used),
                ];
            }

            $due = isset($params['due_date']) && $params['due_date'] !== null ? CarbonImmutable::parse($params['due_date']) : $due;

            if ($due->lt($issue)) {
                $due = $issue;
            }

            $gross = collect($items)->reduce(fn (Money $sum, $i) => $sum->plus($i['amount']), Money::zero($currency));
            $reductions = collect($items)->flatMap(fn ($i) => $i['reductions'])->reduce(fn (Money $sum, $r) => $sum->plus($r['amount']), Money::zero($currency));
            $bills->push([
                'enrolment' => $enrolment,
                'items' => $items,
                'due_date' => $due->toDateString(),
                'subtotal' => $gross->amount(),
                'reductions' => $reductions->amount(),
                'total' => $gross->minus($reductions)->amount(),
            ]);
        }

        return ['term' => $term, 'bills' => $bills, 'skipped' => $skipped];
    }

    /**
     * @param  array<string, mixed>  $bill
     * @param  array<string, mixed>  $params
     */
    private function issue(User $actor, array $bill, AcademicTerm $term, array $params): FeeInvoice
    {
        /** @var StudentEnrolment $enrolment */
        $enrolment = $bill['enrolment'];

        return $this->createInvoice($actor, $enrolment->student, FeeInvoiceKind::Fees, $this->settings->currency(), [
            'academic_year_id' => $term->academic_year_id,
            'academic_term_id' => $term->getKey(),
            'school_class_id' => $enrolment->school_class_id,
            'class_stream_id' => $enrolment->class_stream_id,
            'issue_date' => $params['issue_date'],
            'due_date' => $bill['due_date'],
            'notes' => null,
        ], $bill['items']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function createInvoice(User $actor, Student $student, FeeInvoiceKind $kind, string $currency, array $attributes, array $lines, ?Money $saleDiscount = null): FeeInvoice
    {
        $gross = collect($lines)->reduce(fn (Money $sum, $l) => $sum->plus($l['amount']), Money::zero($currency));
        $reductions = collect($lines)->flatMap(fn ($l) => $l['reductions'] ?? [])->reduce(fn (Money $sum, $r) => $sum->plus($r['amount']), Money::zero($currency));
        $reductions = $saleDiscount !== null ? $reductions->plus($saleDiscount) : $reductions;
        $invoice = (new FeeInvoice)->forceFill($attributes + [
            'number' => $this->settings->nextNumber('fee_invoice'),
            'student_id' => $student->getKey(),
            'kind' => $kind,
            'status' => FeeInvoiceStatus::Issued,
            'currency' => $currency,
            'subtotal' => $gross->amount(),
            'reductions_total' => $reductions->amount(),
            'total' => $gross->minus($reductions)->amount(),
            'amount_paid' => '0.00',
            'issued_by' => $actor->getKey(),
        ]);
        $invoice->save();

        foreach ($lines as $line) {
            $item = (new FeeInvoiceItem)->forceFill([
                'fee_invoice_id' => $invoice->getKey(),
                'kind' => $line['kind'],
                'fee_structure_id' => $line['fee_structure_id'] ?? null,
                'fee_category_id' => $line['fee_category_id'] ?? null,
                'description' => $line['description'],
                'quantity' => $line['quantity'] ?? 1,
                'unit_amount' => $line['unit_amount']->amount(),
                'amount' => $line['amount']->amount(),
                'is_mandatory' => $line['is_mandatory'] ?? true,
                'billing_key' => $line['billing_key'] ?? null,
            ]);
            $item->save();

            foreach ($line['reductions'] ?? [] as $reduction) {
                (new FeeInvoiceItem)->forceFill([
                    'fee_invoice_id' => $invoice->getKey(),
                    'kind' => $reduction['kind'] === 'scholarship' ? FeeInvoiceItemKind::Scholarship : FeeInvoiceItemKind::Discount,
                    'fee_category_id' => $item->fee_category_id,
                    'discount_id' => $reduction['kind'] === 'discount' ? $reduction['model']->getKey() : null,
                    'student_scholarship_id' => $reduction['kind'] === 'scholarship' ? $reduction['model']->getKey() : null,
                    'applies_to_item_id' => $item->getKey(),
                    'description' => $reduction['description'],
                    'quantity' => 1,
                    'unit_amount' => '-'.$reduction['amount']->amount(),
                    'amount' => '-'.$reduction['amount']->amount(),
                ])->save();
            }
        }

        if ($saleDiscount !== null) {
            (new FeeInvoiceItem)->forceFill([
                'fee_invoice_id' => $invoice->getKey(), 'kind' => FeeInvoiceItemKind::Discount, 'description' => 'Sale discount',
                'quantity' => 1, 'unit_amount' => '-'.$saleDiscount->amount(), 'amount' => '-'.$saleDiscount->amount(),
            ])->save();
        }

        return $invoice;
    }

    private function billingKey(int $studentId, FeeStructure $structure, AcademicTerm $term): string
    {
        $period = match ($structure->frequency) {
            FeeFrequency::Termly => 't'.$term->getKey(),
            FeeFrequency::Annual => 'y'.$structure->academic_year_id,
            FeeFrequency::OneTime => 'once',
        };

        return "s{$studentId}-f{$structure->getKey()}-{$period}";
    }

    private function enrolmentOn(Student $student, ?AcademicTerm $term): ?StudentEnrolment
    {
        return StudentEnrolment::query()->where('student_id', $student->getKey())
            ->when($term !== null, fn ($q) => $q->where('academic_year_id', $term->academic_year_id))
            ->orderByRaw("status = 'active' desc")->orderByDesc('enrolled_on')->first();
    }
}

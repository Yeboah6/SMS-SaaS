<?php

namespace App\Services\Finance;

use App\Enums\Finance\ApprovalStatus;
use App\Enums\Finance\ReductionType;
use App\Enums\People\RecordStatus;
use App\Enums\Permission;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\SchoolClass;
use App\Models\Finance\Discount;
use App\Models\Finance\FeeCategory;
use App\Models\Finance\Scholarship;
use App\Models\Finance\StudentScholarship;
use App\Models\People\Student;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
use App\Services\Tenancy\SchoolContext;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Discounts and scholarships. Both are requested with a reason, start as pending and reduce invoices only once
 * approved. Approval (or rejection) needs finance.discounts.approve and someone independent of the request: never the
 * person who asked for it or changed it, whatever their role (Phase 11.1, see IndependentApproval). Nothing is approved
 * automatically, so with no other approver a request stays pending. A reduction never makes a fee line negative:
 * scholarships are applied first, then discounts, each capped at what is left of the line (see apply()). Approved
 * reductions apply to invoices generated afterwards; an invoice already issued keeps its lines (cancel and re-issue it
 * to apply a late discount).
 */
class ReductionService
{
    use AuthorizesActions;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly AuditLogger $audit,
        private readonly IndependentApproval $independence,
    ) {}

    // ---------------------------------------------------------------- discounts

    /**
     * @return array<string, mixed>
     */
    public static function discountRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'discount_type' => ['required', Rule::in(ReductionType::values())],
            'value' => ['required', 'string', FeeSetupService::AMOUNT],
            'target' => ['required', 'in:student,class'],
            'student_id' => ['nullable', 'string', 'required_if:target,student'],
            'school_class_id' => ['nullable', 'integer', 'required_if:target,class'],
            'fee_category_id' => ['nullable', 'integer'],
            'academic_year_id' => ['required', 'integer'],
            'academic_term_id' => ['nullable', 'integer'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createDiscount(User $actor, array $data): Discount
    {
        $this->authorize($actor, Permission::FinanceDiscountsManage);
        $discount = (new Discount)->forceFill($this->discountValues($data) + ['requested_by' => $actor->getKey(), 'status' => ApprovalStatus::Pending]);
        $discount->save();
        $this->audit->record('finance.discount.requested', $discount, ['name' => $discount->name, 'status' => $discount->status->value, 'requested_by' => $actor->getKey(), 'reason' => $discount->reason], null, $actor);

        return $discount;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateDiscount(User $actor, Discount $discount, array $data): Discount
    {
        $this->authorize($actor, Permission::FinanceDiscountsManage);
        $values = $this->discountValues($data);

        // Checked and changed under the row lock that decisions take: an edit that arrives while (or just after) the
        // discount is approved is refused, so an approved discount is always the one its approver saw.
        DB::transaction(function () use ($actor, $discount, $values): void {
            $locked = Discount::query()->whereKey($discount->getKey())->lockForUpdate()->firstOrFail();
            $this->assertPending($locked);
            $locked->forceFill($values);
            $changed = array_keys($locked->getDirty());
            $locked->save();
            $this->audit->record('finance.discount.updated', $locked, ['fields' => $changed], null, $actor);
        });

        return $discount->refresh();
    }

    // ---------------------------------------------------------------- scholarships and awards

    /**
     * @return array<string, mixed>
     */
    public function scholarshipRules(?Scholarship $scholarship = null): array
    {
        return [
            'name' => ['required', 'string', 'max:150', Rule::unique('scholarships', 'name')->where('school_id', $this->context->id())->ignore($scholarship?->getKey())],
            'sponsor' => ['nullable', 'string', 'max:150'],
            'coverage_type' => ['required', Rule::in(ReductionType::values())],
            'value' => ['required', 'string', FeeSetupService::AMOUNT],
            'fee_category_id' => ['nullable', 'integer'],
            'description' => ['nullable', 'string', 'max:500'],
            'status' => ['required', Rule::in(RecordStatus::values())],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveScholarship(User $actor, array $data, ?Scholarship $scholarship = null): Scholarship
    {
        $this->authorize($actor, Permission::FinanceScholarshipsManage);
        $type = ReductionType::from($data['coverage_type']);
        $this->assertValue($type, $data['value']);
        $scholarship ??= new Scholarship;
        $created = ! $scholarship->exists;
        $scholarship->forceFill([
            'name' => $data['name'],
            'sponsor' => $data['sponsor'] ?? null,
            'coverage_type' => $type,
            'value' => Money::of($data['value'], 'GHS')->round()->amount(),
            'fee_category_id' => $this->category($data['fee_category_id'] ?? null)?->getKey(),
            'description' => $data['description'] ?? null,
            'status' => $data['status'],
        ] + ($created ? ['created_by' => $actor->getKey()] : []));

        // What an award gives comes from its scholarship, so once awards are pending or approved the coverage is fixed:
        // changing it would change approved awards without a new approval (Phase 11.1).
        if (! $created && $scholarship->isDirty(['coverage_type', 'value', 'fee_category_id'])
            && StudentScholarship::query()->where('scholarship_id', $scholarship->getKey())->whereIn('status', [ApprovalStatus::Pending->value, ApprovalStatus::Approved->value])->exists()) {
            throw ValidationException::withMessages(['value' => 'This scholarship has pending or approved awards, so its coverage cannot change. Create a new scholarship, or reject or revoke its awards first.']);
        }

        $changed = array_keys($scholarship->getDirty());
        $scholarship->save();
        $this->audit->record($created ? 'finance.scholarship.created' : 'finance.scholarship.updated', $scholarship, $created ? ['name' => $scholarship->name] : ['fields' => $changed], null, $actor);

        return $scholarship;
    }

    /**
     * @return array<string, mixed>
     */
    public static function awardRules(): array
    {
        return [
            'student_id' => ['required', 'string'],
            'academic_year_id' => ['required', 'integer'],
            'academic_term_id' => ['nullable', 'integer'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function award(User $actor, Scholarship $scholarship, array $data): StudentScholarship
    {
        $this->authorize($actor, Permission::FinanceScholarshipsManage);

        if ($scholarship->status !== RecordStatus::Active) {
            throw ValidationException::withMessages(['student_id' => 'This scholarship is inactive.']);
        }

        [$year, $term] = $this->period($data);
        $award = (new StudentScholarship)->forceFill([
            'scholarship_id' => $scholarship->getKey(),
            'student_id' => $this->student($data['student_id'])->getKey(),
            'academic_year_id' => $year->getKey(),
            'academic_term_id' => $term?->getKey(),
            'reason' => $data['reason'],
            'requested_by' => $actor->getKey(),
            'status' => ApprovalStatus::Pending,
        ]);

        try {
            $award->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['student_id' => 'This student already has this scholarship (pending or approved) for that period.']);
        }

        $this->audit->record('finance.scholarship.awarded', $award, ['scholarship' => $scholarship->name, 'status' => $award->status->value, 'requested_by' => $actor->getKey(), 'reason' => $award->reason], null, $actor);

        return $award;
    }

    // ---------------------------------------------------------------- decisions (discounts and awards)

    /**
     * Why $actor may not decide on the request (IndependentApproval::REQUESTED or ::CHANGED), or null when they may as
     * far as independence goes (the permission is checked separately).
     */
    public function conflict(User $actor, Discount|StudentScholarship $reduction): ?string
    {
        return $this->independence->conflict($actor, $reduction, $reduction->requested_by !== null ? (int) $reduction->requested_by : null, $this->event($reduction, 'updated'));
    }

    public function approve(User $actor, Discount|StudentScholarship $reduction, ?string $note = null): void
    {
        $this->decide($actor, $reduction, ApprovalStatus::Approved, $note);
    }

    public function reject(User $actor, Discount|StudentScholarship $reduction, string $note): void
    {
        $this->decide($actor, $reduction, ApprovalStatus::Rejected, $note);
    }

    /** Stops an approved reduction applying to invoices generated from now on. Issued invoices are not changed. */
    public function revoke(User $actor, Discount|StudentScholarship $reduction, string $note): void
    {
        $this->authorize($actor, Permission::FinanceDiscountsApprove);

        // Re-read under a row lock (as decisions do): a second revocation at the same moment, or one made from a copy
        // loaded before someone else revoked it, finds the reduction already revoked instead of revoking it again.
        DB::transaction(function () use ($actor, $reduction, $note): void {
            $locked = $reduction->newQuery()->whereKey($reduction->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== ApprovalStatus::Approved) {
                throw ValidationException::withMessages(['note' => 'Only an approved reduction can be revoked.']);
            }

            $locked->forceFill(['status' => ApprovalStatus::Revoked, 'decided_by' => $actor->getKey(), 'decided_at' => now(), 'decision_note' => $note])->save();
            $this->audit->record($this->event($locked, 'revoked'), $locked, ['note' => $note], null, $actor);
        });

        $reduction->refresh();
    }

    // ---------------------------------------------------------------- applying reductions to invoice lines

    /**
     * Approved discounts and awards that may apply to a student for a term.
     *
     * @return array{scholarships: Collection<int, StudentScholarship>, discounts: Collection<int, Discount>}
     */
    public function approvedFor(Student $student, ?int $classId, AcademicTerm $term): array
    {
        $period = fn ($q) => $q->where('academic_year_id', $term->academic_year_id)
            ->where(fn ($q) => $q->whereNull('academic_term_id')->orWhere('academic_term_id', $term->getKey()));

        return [
            'scholarships' => StudentScholarship::query()->where('student_id', $student->getKey())->where('status', ApprovalStatus::Approved->value)
                ->where($period)->with('scholarship')->orderBy('id')->get()
                ->filter(fn (StudentScholarship $a) => $a->scholarship?->status === RecordStatus::Active)->values(),
            'discounts' => Discount::query()->where('status', ApprovalStatus::Approved->value)->where($period)
                ->where(fn ($q) => $q->where('student_id', $student->getKey())->when($classId !== null, fn ($q) => $q->orWhere('school_class_id', $classId)))
                ->orderBy('id')->get(),
        ];
    }

    /**
     * Reductions for one fee line: scholarships first, then discounts, each capped at what is left of the line. A
     * percentage applies to every matching line; a fixed amount is used once per invoice, spread over the matching
     * lines in order ($used carries what each fixed reduction has already taken from earlier lines of the invoice).
     *
     * @param  array{scholarships: Collection<int, StudentScholarship>, discounts: Collection<int, Discount>}  $approved
     * @param  array<string, Money>  $used
     * @return array<int, array{model: Model, kind: string, description: string, amount: Money}>
     */
    public function apply(array $approved, Money $lineAmount, ?int $categoryId, array &$used = []): array
    {
        $remaining = $lineAmount;
        $lines = [];
        $candidates = [
            ...$approved['scholarships']->map(fn (StudentScholarship $a) => ['model' => $a, 'kind' => 'scholarship', 'type' => $a->scholarship->coverage_type, 'value' => $a->scholarship->value, 'category' => $a->scholarship->fee_category_id, 'name' => 'Scholarship: '.$a->scholarship->name])->all(),
            ...$approved['discounts']->map(fn (Discount $d) => ['model' => $d, 'kind' => 'discount', 'type' => $d->discount_type, 'value' => $d->value, 'category' => $d->fee_category_id, 'name' => 'Discount: '.$d->name])->all(),
        ];

        foreach ($candidates as $candidate) {
            if (! $remaining->isPositive() || ($candidate['category'] !== null && (int) $candidate['category'] !== $categoryId)) {
                continue;
            }

            $key = $candidate['kind'].':'.$candidate['model']->getKey();
            $amount = $candidate['type'] === ReductionType::Percentage
                ? $lineAmount->times(BigDecimal::of($candidate['value'])->dividedBy(100, 6))->round()
                : Money::of($candidate['value'], $lineAmount->currency)->minus($used[$key] ?? Money::zero($lineAmount->currency));

            if ($amount->isGreaterThan($remaining)) {
                $amount = $remaining;
            }

            if ($amount->isPositive()) {
                $lines[] = ['model' => $candidate['model'], 'kind' => $candidate['kind'], 'description' => $candidate['name'], 'amount' => $amount];
                $remaining = $remaining->minus($amount);

                if ($candidate['type'] !== ReductionType::Percentage) {
                    $used[$key] = ($used[$key] ?? Money::zero($lineAmount->currency))->plus($amount);
                }
            }
        }

        return $lines;
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Approves or rejects a pending request. The row is locked, so two approvers deciding at the same moment cannot
     * both succeed, and the decision is refused to anyone who asked for the request or changed it.
     */
    private function decide(User $actor, Discount|StudentScholarship $reduction, ApprovalStatus $status, ?string $note): void
    {
        $this->authorize($actor, Permission::FinanceDiscountsApprove);

        DB::transaction(function () use ($actor, $reduction, $status, $note): void {
            $locked = $reduction->newQuery()->whereKey($reduction->getKey())->lockForUpdate()->firstOrFail();
            $this->assertPending($locked);

            $conflict = $this->conflict($actor, $locked);

            if ($conflict !== null) {
                throw ValidationException::withMessages(['note' => $conflict === IndependentApproval::REQUESTED
                    ? 'Someone else must decide on a request you made.'
                    : 'You changed this request, so someone else must decide on it.']);
            }

            $decidedAt = now();
            $locked->forceFill(['status' => $status, 'decided_by' => $actor->getKey(), 'decided_at' => $decidedAt, 'decision_note' => $note])->save();
            $this->audit->record($this->event($locked, $status === ApprovalStatus::Approved ? 'approved' : 'rejected'), $locked, [
                'decision' => $status->value,
                'requested_by' => $locked->requested_by !== null ? (int) $locked->requested_by : null,
                'decided_by' => $actor->getKey(),
                'decided_at' => $decidedAt->toIso8601String(),
                'note' => $note,
                'request_reason' => $locked->reason,
            ], null, $actor);
        });

        $reduction->refresh();
    }

    private function event(Discount|StudentScholarship $reduction, string $verb): string
    {
        return ($reduction instanceof Discount ? 'finance.discount.' : 'finance.scholarship_award.').$verb;
    }

    private function assertPending(Discount|StudentScholarship $reduction): void
    {
        if ($reduction->status !== ApprovalStatus::Pending) {
            throw ValidationException::withMessages(['note' => 'This request has already been decided.']);
        }
    }

    private function assertValue(ReductionType $type, string $value): void
    {
        $decimal = BigDecimal::of($value);

        if (! $decimal->isPositive()) {
            throw ValidationException::withMessages(['value' => 'The value must be more than zero.']);
        }

        if ($type === ReductionType::Percentage && $decimal->isGreaterThan(100)) {
            throw ValidationException::withMessages(['value' => 'A percentage cannot be more than 100.']);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function discountValues(array $data): array
    {
        $type = ReductionType::from($data['discount_type']);
        $this->assertValue($type, $data['value']);
        [$year, $term] = $this->period($data);
        $student = $data['target'] === 'student' ? $this->student((string) $data['student_id']) : null;
        $class = $data['target'] === 'class' ? SchoolClass::query()->whereKey($data['school_class_id'])->first() : null;

        if ($data['target'] === 'class' && $class === null) {
            throw ValidationException::withMessages(['school_class_id' => 'Choose a class of this school.']);
        }

        return [
            'name' => $data['name'],
            'discount_type' => $type,
            'value' => Money::of($data['value'], 'GHS')->round()->amount(),
            'student_id' => $student?->getKey(),
            'school_class_id' => $class?->getKey(),
            'fee_category_id' => $this->category($data['fee_category_id'] ?? null)?->getKey(),
            'academic_year_id' => $year->getKey(),
            'academic_term_id' => $term?->getKey(),
            'reason' => $data['reason'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: AcademicYear, 1: AcademicTerm|null}
     */
    private function period(array $data): array
    {
        $year = AcademicYear::query()->whereKey($data['academic_year_id'])->first();
        $term = isset($data['academic_term_id']) ? AcademicTerm::query()->whereKey($data['academic_term_id'])->first() : null;

        if ($year === null) {
            throw ValidationException::withMessages(['academic_year_id' => 'Choose an academic year.']);
        }

        if (isset($data['academic_term_id']) && ($term === null || (int) $term->academic_year_id !== (int) $year->getKey())) {
            throw ValidationException::withMessages(['academic_term_id' => 'Choose a term of the selected academic year.']);
        }

        return [$year, $term];
    }

    private function student(string $publicId): Student
    {
        return Student::query()->where('public_id', $publicId)->first()
            ?? throw ValidationException::withMessages(['student_id' => 'Choose a student of this school.']);
    }

    private function category(mixed $id): ?FeeCategory
    {
        if ($id === null || $id === '') {
            return null;
        }

        return FeeCategory::query()->whereKey($id)->first() ?? throw ValidationException::withMessages(['fee_category_id' => 'Choose a fee category of this school.']);
    }
}

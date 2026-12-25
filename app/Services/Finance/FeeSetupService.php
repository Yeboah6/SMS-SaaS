<?php

namespace App\Services\Finance;

use App\Enums\Finance\FeeFrequency;
use App\Enums\Finance\FeeStructureStatus;
use App\Enums\People\EnrolmentStatus;
use App\Enums\People\RecordStatus;
use App\Enums\Permission;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\SchoolClass;
use App\Models\Finance\FeeCategory;
use App\Models\Finance\FeeStructure;
use App\Models\Finance\FeeStructureClass;
use App\Models\Finance\StudentFeeAssignment;
use App\Models\People\Student;
use App\Models\People\StudentEnrolment;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
use App\Services\Tenancy\SchoolContext;
use App\Support\Money;
use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Fee categories, fee structures (amount, academic period, frequency, classes, due date) and the students who take
 * optional fees. A structure can be billed only while active. Two active mandatory structures of the same category
 * may not cover the same class in overlapping periods of the same year, so a student cannot be charged a fee twice.
 * Once a structure has been billed, its amount, period, frequency and classes are fixed (invoices keep their own
 * copy of each line); deactivate it and create a new one to change them.
 */
class FeeSetupService
{
    use AuthorizesActions;

    public const AMOUNT = 'regex:/^\d{1,10}(\.\d{1,2})?$/';

    public function __construct(
        private readonly SchoolContext $context,
        private readonly FinanceSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    // ---------------------------------------------------------------- categories

    /**
     * @return array<string, mixed>
     */
    public function categoryRules(?FeeCategory $category = null): array
    {
        $school = $this->context->id();

        return [
            'name' => ['required', 'string', 'max:100', Rule::unique('fee_categories', 'name')->where('school_id', $school)->ignore($category?->getKey())],
            'code' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9_-]+$/', Rule::unique('fee_categories', 'code')->where('school_id', $school)->ignore($category?->getKey())],
            'description' => ['nullable', 'string', 'max:500'],
            'status' => ['required', Rule::in(RecordStatus::values())],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveCategory(User $actor, array $data, ?FeeCategory $category = null): FeeCategory
    {
        $this->authorize($actor, Permission::FinanceFeeCategoriesManage);
        $category ??= new FeeCategory;
        $created = ! $category->exists;
        $category->forceFill([
            'name' => $data['name'],
            'code' => isset($data['code']) && $data['code'] !== '' ? strtoupper($data['code']) : null,
            'description' => $data['description'] ?? null,
            'status' => $data['status'],
        ]);
        $changed = array_keys($category->getDirty());
        $category->save();
        $this->audit->record($created ? 'finance.fee_category.created' : 'finance.fee_category.updated', $category, $created ? ['name' => $category->name] : ['fields' => $changed], null, $actor);

        return $category;
    }

    // ---------------------------------------------------------------- structures

    /**
     * @return array<string, mixed>
     */
    public function structureRules(): array
    {
        return [
            'fee_category_id' => ['required', 'integer'],
            'academic_year_id' => ['required', 'integer'],
            'academic_term_id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'amount' => ['required', 'string', self::AMOUNT],
            'frequency' => ['required', Rule::in(FeeFrequency::values())],
            'is_mandatory' => ['required', 'boolean'],
            'applies_to_all_classes' => ['required', 'boolean'],
            'class_ids' => ['array'],
            'class_ids.*' => ['integer'],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'due_days' => ['nullable', 'integer', 'between:0,365'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createStructure(User $actor, array $data): FeeStructure
    {
        $this->authorize($actor, Permission::FinanceFeeStructuresManage);
        $values = $this->structureValues($data);

        return DB::transaction(function () use ($actor, $values): FeeStructure {
            $structure = (new FeeStructure)->forceFill([
                ...$values['attributes'], 'status' => FeeStructureStatus::Draft, 'created_by' => $actor->getKey(), 'currency' => $this->settings->currency(),
            ]);
            $structure->save();
            $this->syncClasses($structure, $values['classes']);
            $this->audit->record('finance.fee_structure.created', $structure, ['name' => $structure->name, 'amount' => $structure->amount], null, $actor);

            return $structure;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateStructure(User $actor, FeeStructure $structure, array $data): FeeStructure
    {
        $this->authorize($actor, Permission::FinanceFeeStructuresManage);
        $values = $this->structureValues($data);

        return DB::transaction(function () use ($actor, $structure, $values): FeeStructure {
            $structure = FeeStructure::query()->whereKey($structure->getKey())->lockForUpdate()->firstOrFail();
            $classIds = $values['classes'];

            if ($structure->hasBeenBilled()) {
                $fixed = ['fee_category_id', 'academic_year_id', 'academic_term_id', 'amount', 'frequency', 'is_mandatory', 'applies_to_all_classes'];
                $changed = collect($fixed)->filter(fn (string $key) => $this->normalise($structure->getAttribute($key)) !== $this->normalise($values['attributes'][$key]));
                $current = $structure->classLinks()->pluck('school_class_id')->map(fn ($id) => (int) $id)->sort()->values()->all();

                if ($changed->isNotEmpty() || $current !== collect($classIds)->sort()->values()->all()) {
                    throw ValidationException::withMessages(['amount' => 'This fee has already been billed, so its amount, period, frequency and classes cannot change. Deactivate it and create a new fee structure instead.']);
                }
            }

            $structure->forceFill($values['attributes']);
            $changedFields = array_keys($structure->getDirty());
            $structure->save();
            $this->syncClasses($structure, $classIds);

            if ($structure->status === FeeStructureStatus::Active) {
                $this->assertNoOverlap($structure);
            }

            $this->audit->record('finance.fee_structure.updated', $structure, ['fields' => $changedFields], null, $actor);

            return $structure;
        });
    }

    public function activate(User $actor, FeeStructure $structure): FeeStructure
    {
        $this->authorize($actor, Permission::FinanceFeeStructuresManage);

        return DB::transaction(function () use ($actor, $structure): FeeStructure {
            $structure = FeeStructure::query()->whereKey($structure->getKey())->lockForUpdate()->firstOrFail();

            if ($structure->status === FeeStructureStatus::Active) {
                return $structure;
            }

            if ($structure->category()->first(['id', 'status'])?->status !== RecordStatus::Active) {
                throw ValidationException::withMessages(['status' => 'The fee category is inactive. Activate the category first.']);
            }

            if (! $structure->applies_to_all_classes && ! $structure->classLinks()->exists()) {
                throw ValidationException::withMessages(['status' => 'Choose at least one class before activating this fee.']);
            }

            $structure->forceFill(['status' => FeeStructureStatus::Active, 'activated_at' => now(), 'deactivated_at' => null])->save();
            $this->assertNoOverlap($structure);
            $this->audit->record('finance.fee_structure.activated', $structure, ['name' => $structure->name], null, $actor);

            return $structure;
        });
    }

    public function deactivate(User $actor, FeeStructure $structure): FeeStructure
    {
        $this->authorize($actor, Permission::FinanceFeeStructuresManage);

        if ($structure->status !== FeeStructureStatus::Active) {
            throw ValidationException::withMessages(['status' => 'Only an active fee can be deactivated.']);
        }

        $structure->forceFill(['status' => FeeStructureStatus::Inactive, 'deactivated_at' => now()])->save();
        $this->audit->record('finance.fee_structure.deactivated', $structure, ['name' => $structure->name], null, $actor);

        return $structure;
    }

    /** Only a draft that was never billed can be deleted; anything else is deactivated and kept. */
    public function delete(User $actor, FeeStructure $structure): void
    {
        $this->authorize($actor, Permission::FinanceFeeStructuresManage);

        if ($structure->status !== FeeStructureStatus::Draft || $structure->hasBeenBilled()) {
            throw ValidationException::withMessages(['status' => 'Only a draft fee that has never been billed can be deleted. Deactivate it instead.']);
        }

        DB::transaction(function () use ($actor, $structure): void {
            $structure->classLinks()->delete();
            $structure->assignments()->delete();
            $this->audit->record('finance.fee_structure.deleted', $structure, ['name' => $structure->name], null, $actor);
            $structure->delete();
        });
    }

    // ---------------------------------------------------------------- optional fee assignments

    /**
     * Adds students to an optional fee. Each must be actively enrolled in the fee's year in one of its classes and not
     * already on another active optional fee of the same category for an overlapping period.
     *
     * @param  array<int, int>  $studentIds
     */
    public function assignStudents(User $actor, FeeStructure $structure, array $studentIds): int
    {
        $this->authorize($actor, Permission::FinanceFeeStructuresManage);

        if ($structure->is_mandatory) {
            throw ValidationException::withMessages(['student_ids' => 'Mandatory fees apply to every student of their classes; only optional fees are assigned.']);
        }

        $eligible = $this->eligibleEnrolments($structure)->whereIn('student_id', $studentIds)->pluck('student_id')->map(fn ($id) => (int) $id)->unique();

        if ($eligible->count() !== count(array_unique($studentIds))) {
            throw ValidationException::withMessages(['student_ids' => 'Every student must be enrolled this year in a class the fee applies to.']);
        }

        $others = FeeStructure::query()->where('id', '!=', $structure->getKey())->where('fee_category_id', $structure->fee_category_id)
            ->where('academic_year_id', $structure->academic_year_id)->where('status', FeeStructureStatus::Active->value)->where('is_mandatory', false)
            ->get()->filter(fn (FeeStructure $other) => $this->periodsOverlap($structure, $other))->modelKeys();

        if ($others !== [] && StudentFeeAssignment::query()->whereIn('fee_structure_id', $others)->whereIn('student_id', $eligible)->exists()) {
            throw ValidationException::withMessages(['student_ids' => 'Some of these students already take another optional fee of this category for the same period.']);
        }

        $added = 0;

        DB::transaction(function () use ($actor, $structure, $eligible, &$added): void {
            $existing = StudentFeeAssignment::query()->where('fee_structure_id', $structure->getKey())->pluck('student_id')->map(fn ($id) => (int) $id)->all();

            foreach ($eligible->diff($existing) as $studentId) {
                (new StudentFeeAssignment)->forceFill(['student_id' => $studentId, 'fee_structure_id' => $structure->getKey(), 'assigned_by' => $actor->getKey()])->save();
                $added++;
            }
        });

        $this->audit->record('finance.fee_assignment.added', $structure, ['students' => $added], null, $actor);

        return $added;
    }

    public function unassignStudent(User $actor, FeeStructure $structure, Student $student): void
    {
        $this->authorize($actor, Permission::FinanceFeeStructuresManage);
        StudentFeeAssignment::query()->where('fee_structure_id', $structure->getKey())->where('student_id', $student->getKey())->delete();
        $this->audit->record('finance.fee_assignment.removed', $structure, ['student' => $student->public_id], null, $actor);
    }

    /**
     * Active enrolments in the structure's year and classes.
     *
     * @return Builder<StudentEnrolment>
     */
    public function eligibleEnrolments(FeeStructure $structure): Builder
    {
        return StudentEnrolment::query()->where('academic_year_id', $structure->academic_year_id)->where('status', EnrolmentStatus::Active->value)
            ->when(! $structure->applies_to_all_classes, fn ($q) => $q->whereIn('school_class_id', $structure->classLinks()->pluck('school_class_id')));
    }

    // ---------------------------------------------------------------- rules

    public function periodsOverlap(FeeStructure $a, FeeStructure $b): bool
    {
        if ((int) $a->academic_year_id !== (int) $b->academic_year_id) {
            return false;
        }

        // Two termly fees for different single terms are the only combination that never bills the same period.
        return ! ($a->frequency === FeeFrequency::Termly && $b->frequency === FeeFrequency::Termly
            && $a->academic_term_id !== null && $b->academic_term_id !== null && (int) $a->academic_term_id !== (int) $b->academic_term_id);
    }

    private function assertNoOverlap(FeeStructure $structure): void
    {
        if (! $structure->is_mandatory) {
            return;
        }

        $classes = $structure->classLinks()->pluck('school_class_id')->map(fn ($id) => (int) $id);
        $conflict = FeeStructure::query()->where('id', '!=', $structure->getKey())->where('fee_category_id', $structure->fee_category_id)
            ->where('academic_year_id', $structure->academic_year_id)->where('status', FeeStructureStatus::Active->value)->where('is_mandatory', true)
            ->with('classLinks')->lockForUpdate()->get()
            ->first(function (FeeStructure $other) use ($structure, $classes): bool {
                $otherClasses = $other->classLinks->pluck('school_class_id')->map(fn ($id) => (int) $id);
                $sharesClass = $structure->applies_to_all_classes || $other->applies_to_all_classes || $classes->intersect($otherClasses)->isNotEmpty();

                return $sharesClass && $this->periodsOverlap($structure, $other);
            });

        if ($conflict !== null) {
            throw ValidationException::withMessages(['status' => "“{$conflict->name}” already charges this fee category to some of these classes for an overlapping period. Deactivate it or change the classes or term."]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{attributes: array<string, mixed>, classes: array<int, int>}
     */
    private function structureValues(array $data): array
    {
        $errors = [];
        $category = FeeCategory::query()->whereKey($data['fee_category_id'])->first();
        $year = AcademicYear::query()->whereKey($data['academic_year_id'])->first();
        $frequency = FeeFrequency::from($data['frequency']);
        $term = isset($data['academic_term_id']) ? AcademicTerm::query()->whereKey($data['academic_term_id'])->first() : null;

        if ($category === null) {
            $errors['fee_category_id'] = 'Choose a fee category.';
        }

        if ($year === null) {
            $errors['academic_year_id'] = 'Choose an academic year.';
        }

        if (isset($data['academic_term_id']) && ($term === null || (int) $term->academic_year_id !== (int) $year?->getKey())) {
            $errors['academic_term_id'] = 'Choose a term of the selected academic year.';
        }

        if ($term !== null && $frequency !== FeeFrequency::Termly) {
            $errors['academic_term_id'] = 'Only a termly fee can be limited to one term.';
        }

        if ($frequency === FeeFrequency::Termly && $term === null && ! empty($data['due_date'])) {
            $errors['due_date'] = 'A fee charged every term needs a number of days instead of a fixed due date.';
        }

        if (! Money::of($data['amount'], 'GHS')->isPositive()) {
            $errors['amount'] = 'The amount must be more than zero.';
        }

        $classIds = $data['applies_to_all_classes'] ? [] : collect($data['class_ids'] ?? [])->map(fn ($id) => (int) $id)->unique()->values()->all();

        if (! $data['applies_to_all_classes']) {
            if ($classIds === []) {
                $errors['class_ids'] = 'Choose the classes this fee applies to.';
            } elseif (SchoolClass::query()->whereIn('id', $classIds)->count() !== count($classIds)) {
                $errors['class_ids'] = 'Choose classes of this school.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'attributes' => [
                'fee_category_id' => $category->getKey(),
                'academic_year_id' => $year->getKey(),
                'academic_term_id' => $term?->getKey(),
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'amount' => Money::of($data['amount'], 'GHS')->round()->amount(),
                'frequency' => $frequency,
                'is_mandatory' => (bool) $data['is_mandatory'],
                'applies_to_all_classes' => (bool) $data['applies_to_all_classes'],
                'due_date' => $data['due_date'] ?? null,
                'due_days' => isset($data['due_days']) && $data['due_days'] !== '' ? (int) $data['due_days'] : null,
            ],
            'classes' => $classIds,
        ];
    }

    private function normalise(mixed $value): string
    {
        return match (true) {
            $value instanceof BackedEnum => (string) $value->value,
            is_bool($value) => $value ? '1' : '0',
            $value === null => '',
            default => (string) $value,
        };
    }

    /**
     * @param  array<int, int>  $classIds
     */
    private function syncClasses(FeeStructure $structure, array $classIds): void
    {
        $current = $structure->classLinks()->pluck('school_class_id')->map(fn ($id) => (int) $id);
        FeeStructureClass::query()->where('fee_structure_id', $structure->getKey())->whereNotIn('school_class_id', $classIds ?: [0])->delete();

        foreach (collect($classIds)->diff($current) as $classId) {
            (new FeeStructureClass)->forceFill(['fee_structure_id' => $structure->getKey(), 'school_class_id' => $classId])->save();
        }
    }

    /**
     * Class ids a structure covers (null: all classes).
     *
     * @return Collection<int, int>|null
     */
    public function classIds(FeeStructure $structure): ?Collection
    {
        return $structure->applies_to_all_classes ? null : $structure->classLinks()->pluck('school_class_id')->map(fn ($id) => (int) $id);
    }
}

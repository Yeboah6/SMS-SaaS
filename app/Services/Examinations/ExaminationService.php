<?php

namespace App\Services\Examinations;

use App\Enums\Academic\ExaminationStatus;
use App\Enums\AcademicStatus;
use App\Enums\People\RecordStatus;
use App\Enums\Permission;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\GradingSystem;
use App\Models\Examinations\AssessmentComponent;
use App\Models\Examinations\AssessmentMark;
use App\Models\Examinations\Examination;
use App\Models\Examinations\ExaminationPaper;
use App\Models\Examinations\ExaminationType;
use App\Models\Examinations\ResultPublication;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
use App\Services\Tenancy\SchoolContext;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Examination types and examinations of a term with their weighted components. An examination moves from draft
 * (set-up: components, schedule) to open (marks entry) to published (results released). Components can change only
 * in draft, because marks are entered against them; going back to draft is allowed while no mark exists.
 */
class ExaminationService
{
    use AuthorizesActions;

    public const MAX_COMPONENTS = 6;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function typeRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:255'],
            'status' => ['sometimes', Rule::in([RecordStatus::Active->value, RecordStatus::Inactive->value])],
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        return [
            'examination_type_id' => ['required', 'integer'],
            'academic_term_id' => ['required', 'integer'],
            'grading_system_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'components' => ['required', 'array', 'min:1', 'max:'.self::MAX_COMPONENTS],
            'components.*.name' => ['required', 'string', 'max:60', 'distinct:ignore_case'],
            'components.*.max_score' => ['required', 'numeric', 'gt:0', 'max:1000', 'decimal:0,2'],
            'components.*.weight' => ['required', 'numeric', 'gt:0', 'max:100', 'decimal:0,2'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data  validated with typeRules()
     */
    public function createType(User $actor, array $data): ExaminationType
    {
        $this->authorize($actor, Permission::ExaminationsManage, 'You do not have permission to manage examinations.');
        $this->context->schoolOrFail();
        $this->assertTypeNameFree($data['name'], null);

        $type = (new ExaminationType)->forceFill([
            'name' => trim($data['name']),
            'description' => $data['description'] ?? null,
            'status' => $data['status'] ?? RecordStatus::Active->value,
        ]);
        $this->uniqueGuard(fn () => $type->save(), 'name', 'Another examination type already has this name.');
        $this->audit->record('examinations.type_created', $type, ['name' => $type->name], actor: $actor);

        return $type;
    }

    /**
     * @param  array<string, mixed>  $data  validated with typeRules()
     */
    public function updateType(User $actor, ExaminationType $type, array $data): ExaminationType
    {
        $this->authorize($actor, Permission::ExaminationsManage, 'You do not have permission to manage examinations.');
        $this->assertTypeNameFree($data['name'], $type);

        $type->forceFill([
            'name' => trim($data['name']),
            'description' => $data['description'] ?? null,
            'status' => $data['status'] ?? $type->status->value,
        ]);
        $changes = array_keys($type->getDirty());
        $this->uniqueGuard(fn () => $type->save(), 'name', 'Another examination type already has this name.');
        $this->audit->record('examinations.type_updated', $type, ['name' => $type->name, 'changed' => $changes], actor: $actor);

        return $type;
    }

    public function deleteType(User $actor, ExaminationType $type): void
    {
        $this->authorize($actor, Permission::ExaminationsManage, 'You do not have permission to manage examinations.');

        if (Examination::query()->where('examination_type_id', $type->getKey())->exists()) {
            throw ValidationException::withMessages(['type' => "{$type->name} is used by examinations. Make it inactive instead."]);
        }

        $type->delete();
        $this->audit->record('examinations.type_deleted', null, ['name' => $type->name], actor: $actor);
    }

    /**
     * @param  array<string, mixed>  $data  validated with rules()
     */
    public function create(User $actor, array $data): Examination
    {
        $this->authorize($actor, Permission::ExaminationsManage, 'You do not have permission to manage examinations.');
        $this->context->schoolOrFail();
        [$type, $term, $grading] = $this->resolve($data, null);
        $this->assertComponents($data['components']);

        $examination = $this->uniqueGuard(fn () => DB::transaction(function () use ($actor, $data, $type, $term, $grading): Examination {
            $examination = (new Examination)->forceFill([
                'examination_type_id' => $type->getKey(),
                'academic_year_id' => $term->academic_year_id,
                'academic_term_id' => $term->getKey(),
                'grading_system_id' => $grading->getKey(),
                'name' => trim($data['name']),
                'description' => $data['description'] ?? null,
                'starts_on' => $data['starts_on'],
                'ends_on' => $data['ends_on'],
                'status' => ExaminationStatus::Draft->value,
                'created_by' => $actor->getKey(),
            ]);
            $examination->save();
            $this->writeComponents($examination, $data['components']);

            return $examination;
        }), 'name', 'This term already has an examination with this name.');

        $this->audit->record('examinations.created', $examination, ['name' => $examination->name, 'term' => $term->name], actor: $actor);

        return $examination;
    }

    /**
     * Draft: everything can change. Open: only the name, description and dates (the dates must still contain every
     * scheduled paper). Published: nothing until the results are withdrawn.
     *
     * @param  array<string, mixed>  $data  validated with rules()
     */
    public function update(User $actor, Examination $examination, array $data): Examination
    {
        $this->authorize($actor, Permission::ExaminationsManage, 'You do not have permission to manage examinations.');

        DB::transaction(function () use ($data, $examination) {
            $locked = Examination::query()->whereKey($examination->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->isPublished()) {
                throw ValidationException::withMessages(['name' => 'Results of this examination are published. Withdraw them before changing the examination.']);
            }

            [$type, $term, $grading] = $this->resolve($data, $locked);

            if ($locked->isOpen()) {
                $components = $locked->components()->get(['name', 'max_score', 'weight'])->map(fn ($c) => [mb_strtolower($c->name), (string) BigDecimal::of($c->max_score)->toScale(2), (string) BigDecimal::of($c->weight)->toScale(2)])->all();
                $submitted = collect($data['components'])->values()->map(fn ($c) => [mb_strtolower(trim($c['name'])), (string) BigDecimal::of((string) $c['max_score'])->toScale(2), (string) BigDecimal::of((string) $c['weight'])->toScale(2)])->all();

                if ((int) $type->getKey() !== (int) $locked->examination_type_id || (int) $term->getKey() !== (int) $locked->academic_term_id
                    || (int) $grading->getKey() !== (int) $locked->grading_system_id || $components !== $submitted) {
                    throw ValidationException::withMessages(['components' => 'Marks entry is open. Return the examination to draft to change its type, term, grading system or components.']);
                }
            } else {
                $this->assertComponents($data['components']);
            }

            $outside = ExaminationPaper::query()->where('examination_id', $locked->getKey())->whereNotNull('paper_date')
                ->where(fn ($q) => $q->where('paper_date', '<', $data['starts_on'])->orWhere('paper_date', '>', $data['ends_on']))->count();

            if ($outside > 0) {
                throw ValidationException::withMessages(['starts_on' => "{$outside} scheduled ".str('paper')->plural($outside).' would fall outside these dates. Move them first.']);
            }

            $locked->forceFill([
                'examination_type_id' => $type->getKey(),
                'academic_year_id' => $term->academic_year_id,
                'academic_term_id' => $term->getKey(),
                'grading_system_id' => $grading->getKey(),
                'name' => trim($data['name']),
                'description' => $data['description'] ?? null,
                'starts_on' => $data['starts_on'],
                'ends_on' => $data['ends_on'],
            ]);
            $this->uniqueGuard(fn () => $locked->save(), 'name', 'This term already has an examination with this name.');

            if ($locked->isDraft()) {
                AssessmentComponent::query()->where('examination_id', $locked->getKey())->delete();
                $this->writeComponents($locked, $data['components']);
            }
        });

        $this->audit->record('examinations.updated', $examination, ['name' => $data['name']], actor: $actor);

        return $examination->refresh();
    }

    /** Opens marks entry. The weights must add up to 100 and the grading system must have grades. */
    public function open(User $actor, Examination $examination): Examination
    {
        $this->authorize($actor, Permission::ExaminationsManage, 'You do not have permission to manage examinations.');

        DB::transaction(function () use ($examination) {
            $locked = Examination::query()->whereKey($examination->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->isDraft()) {
                throw ValidationException::withMessages(['status' => 'Only a draft examination can be opened for marks entry.']);
            }

            $components = AssessmentComponent::query()->where('examination_id', $locked->getKey())->get();
            $total = $components->reduce(fn (BigDecimal $sum, $c) => $sum->plus(BigDecimal::of($c->weight)), BigDecimal::zero());

            if ($components->isEmpty() || ! $total->isEqualTo(100)) {
                throw ValidationException::withMessages(['components' => 'The component weights must add up to 100.']);
            }

            if (! DB::table('grading_bands')->where('grading_system_id', $locked->grading_system_id)->exists()) {
                throw ValidationException::withMessages(['grading_system_id' => 'The grading system has no grades.']);
            }

            if (! ExaminationPaper::query()->where('examination_id', $locked->getKey())->exists()) {
                throw ValidationException::withMessages(['papers' => 'Schedule at least one paper before opening marks entry.']);
            }

            $locked->forceFill(['status' => ExaminationStatus::Open->value])->save();
        });

        $this->audit->record('examinations.opened', $examination, ['name' => $examination->name], actor: $actor);

        return $examination->refresh();
    }

    /** Back to set-up, allowed while no mark has been entered. */
    public function backToDraft(User $actor, Examination $examination): Examination
    {
        $this->authorize($actor, Permission::ExaminationsManage, 'You do not have permission to manage examinations.');

        DB::transaction(function () use ($examination) {
            $locked = Examination::query()->whereKey($examination->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->isOpen()) {
                throw ValidationException::withMessages(['status' => 'Only an examination open for marks entry can go back to draft.']);
            }

            if (AssessmentMark::query()->where('examination_id', $locked->getKey())->exists()) {
                throw ValidationException::withMessages(['status' => 'Marks have been entered, so the examination cannot go back to draft.']);
            }

            $locked->forceFill(['status' => ExaminationStatus::Draft->value])->save();
        });

        $this->audit->record('examinations.reverted_to_draft', $examination, ['name' => $examination->name], actor: $actor);

        return $examination->refresh();
    }

    /** Deletes a draft examination that never had marks or results. */
    public function delete(User $actor, Examination $examination): void
    {
        $this->authorize($actor, Permission::ExaminationsManage, 'You do not have permission to manage examinations.');

        DB::transaction(function () use ($examination) {
            $locked = Examination::query()->whereKey($examination->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->isDraft() || AssessmentMark::query()->where('examination_id', $locked->getKey())->exists()
                || ResultPublication::query()->where('examination_id', $locked->getKey())->exists()) {
                throw ValidationException::withMessages(['examination' => 'Only a draft examination without marks or results can be deleted.']);
            }

            ExaminationPaper::query()->where('examination_id', $locked->getKey())->delete();
            AssessmentComponent::query()->where('examination_id', $locked->getKey())->delete();
            $locked->delete();
        });

        $this->audit->record('examinations.deleted', null, ['name' => $examination->name], actor: $actor);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: ExaminationType, 1: AcademicTerm, 2: GradingSystem}
     */
    private function resolve(array $data, ?Examination $current): array
    {
        $type = ExaminationType::query()->find($data['examination_type_id']);

        if ($type === null || ($type->status !== RecordStatus::Active && (int) $current?->examination_type_id !== (int) $type->getKey())) {
            throw ValidationException::withMessages(['examination_type_id' => 'Choose an active examination type.']);
        }

        $term = AcademicTerm::query()->with('academicYear')->find($data['academic_term_id']);

        if ($term === null) {
            throw ValidationException::withMessages(['academic_term_id' => 'Choose a term of this school.']);
        }

        if ($term->status === AcademicStatus::Closed || $term->academicYear?->status === AcademicStatus::Closed) {
            throw ValidationException::withMessages(['academic_term_id' => "{$term->name} is closed."]);
        }

        $grading = GradingSystem::query()->find($data['grading_system_id']);

        if ($grading === null || (! $grading->is_active && (int) $current?->grading_system_id !== (int) $grading->getKey())) {
            throw ValidationException::withMessages(['grading_system_id' => 'Choose an active grading system.']);
        }

        $starts = CarbonImmutable::parse($data['starts_on']);
        $ends = CarbonImmutable::parse($data['ends_on']);

        if ($starts->lt($term->start_date) || $ends->gt($term->end_date)) {
            throw ValidationException::withMessages(['starts_on' => "The examination must fall within {$term->name} ({$term->start_date->format('j M Y')} to {$term->end_date->format('j M Y')})."]);
        }

        $taken = Examination::query()->where('academic_term_id', $term->getKey())->where('name', trim($data['name']))
            ->when($current !== null, fn ($q) => $q->whereKeyNot($current->getKey()))->exists();

        if ($taken) {
            throw ValidationException::withMessages(['name' => 'This term already has an examination with this name.']);
        }

        return [$type, $term, $grading];
    }

    /**
     * @param  array<int, array<string, mixed>>  $components
     */
    private function assertComponents(array $components): void
    {
        $total = collect($components)->reduce(fn (BigDecimal $sum, $c) => $sum->plus(BigDecimal::of((string) $c['weight'])), BigDecimal::zero());

        if (! $total->isEqualTo(100)) {
            throw ValidationException::withMessages(['components' => "The component weights must add up to 100 (they add up to {$total->toScale(2)})."]);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $components
     */
    private function writeComponents(Examination $examination, array $components): void
    {
        foreach (array_values($components) as $i => $component) {
            (new AssessmentComponent)->forceFill([
                'examination_id' => $examination->getKey(),
                'name' => trim($component['name']),
                'max_score' => (string) $component['max_score'],
                'weight' => (string) $component['weight'],
                'sort_order' => $i + 1,
            ])->save();
        }
    }

    private function assertTypeNameFree(string $name, ?ExaminationType $type): void
    {
        $taken = ExaminationType::query()->where('name', trim($name))
            ->when($type !== null, fn ($q) => $q->whereKeyNot($type->getKey()))->exists();

        if ($taken) {
            throw ValidationException::withMessages(['name' => 'Another examination type already has this name.']);
        }
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     */
    private function uniqueGuard(\Closure $callback, string $field, string $message): mixed
    {
        try {
            return $callback();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}

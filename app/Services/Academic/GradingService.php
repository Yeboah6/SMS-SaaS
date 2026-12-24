<?php

namespace App\Services\Academic;

use App\Enums\Permission;
use App\Models\Academic\GradingSystem;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Tenancy\SchoolContext;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * School-defined grading scales. Scores are percentages from 0 to 100; each band covers an inclusive range and no two
 * bands of a system may overlap. Comparisons use exact decimals. Grade points are optional and the school's own.
 * Editing a system replaces its bands: published results keep the grade (code, remark, points, pass) they were
 * published with, so a change only affects results computed afterwards.
 */
class GradingService
{
    public const MAX_BANDS = 20;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        $score = ['required', 'numeric', 'between:0,100', 'decimal:0,2'];

        return [
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_default' => ['sometimes', 'boolean'],
            'bands' => ['required', 'array', 'min:1', 'max:'.self::MAX_BANDS],
            'bands.*.code' => ['required', 'string', 'max:10', 'regex:/^[A-Za-z0-9+\-]+$/'],
            'bands.*.description' => ['nullable', 'string', 'max:100'],
            'bands.*.min_score' => $score,
            'bands.*.max_score' => $score,
            'bands.*.remark' => ['nullable', 'string', 'max:100'],
            'bands.*.grade_point' => ['nullable', 'numeric', 'between:0,99.99', 'decimal:0,2'],
            'bands.*.is_pass' => ['required', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data  validated with rules()
     */
    public function create(User $actor, array $data): GradingSystem
    {
        $this->authorize($actor);
        $this->validateBands($data['bands']);
        $this->assertNameFree($data['name'], null);

        $system = $this->guarded(fn () => DB::transaction(function () use ($data): GradingSystem {
            $system = GradingSystem::create(['name' => trim($data['name']), 'description' => $data['description'] ?? null, 'is_active' => true]);
            $this->writeBands($system, $data['bands']);

            // The first scale of a school becomes its default.
            if (! empty($data['is_default']) || ! GradingSystem::query()->where('is_default', true)->exists()) {
                $this->setDefault($system);
            }

            return $system;
        }));

        $this->audit->record('grading.system_created', $system, ['name' => $system->name, 'bands' => count($data['bands'])], null, $actor);

        return $system->refresh();
    }

    /**
     * @param  array<string, mixed>  $data  validated with rules()
     */
    public function update(User $actor, GradingSystem $system, array $data): GradingSystem
    {
        $this->authorize($actor);
        $this->validateBands($data['bands']);
        $this->assertNameFree($data['name'], $system);

        $this->guarded(fn () => DB::transaction(function () use ($system, $data): void {
            $locked = GradingSystem::query()->whereKey($system->getKey())->lockForUpdate()->firstOrFail();
            $locked->fill(['name' => trim($data['name']), 'description' => $data['description'] ?? null])->save();
            $locked->bands()->delete();
            $this->writeBands($locked, $data['bands']);

            if (! empty($data['is_default'])) {
                $this->setDefault($locked);
            }
        }));

        $this->audit->record('grading.system_updated', $system, ['name' => $data['name'], 'bands' => count($data['bands'])], null, $actor);

        return $system->refresh();
    }

    public function makeDefault(User $actor, GradingSystem $system): GradingSystem
    {
        $this->authorize($actor);

        DB::transaction(fn () => $this->setDefault($system));

        $this->audit->record('grading.default_changed', $system, ['name' => $system->name], null, $actor);

        return $system->refresh();
    }

    public function hasSystem(): bool
    {
        return GradingSystem::query()->where('is_active', true)->exists();
    }

    /**
     * @param  array<int, array<string, mixed>>  $bands
     */
    private function validateBands(array $bands): void
    {
        $errors = [];
        $bands = array_values($bands);
        $codes = [];

        foreach ($bands as $i => $band) {
            $min = BigDecimal::of((string) $band['min_score']);
            $max = BigDecimal::of((string) $band['max_score']);
            $code = strtoupper(trim((string) $band['code']));

            if ($min->isGreaterThan($max)) {
                $errors["bands.{$i}.min_score"] = 'The minimum cannot be above the maximum.';
            }

            if (in_array($code, $codes, true)) {
                $errors["bands.{$i}.code"] = 'Each grade needs its own code.';
            }

            $codes[] = $code;

            foreach (array_slice($bands, 0, $i, true) as $j => $other) {
                if ($min->isLessThanOrEqualTo(BigDecimal::of((string) $other['max_score'])) && BigDecimal::of((string) $other['min_score'])->isLessThanOrEqualTo($max)) {
                    $errors["bands.{$i}.min_score"] ??= 'This range overlaps grade '.strtoupper((string) $other['code']).'.';
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $bands
     */
    private function writeBands(GradingSystem $system, array $bands): void
    {
        foreach (array_values($bands) as $i => $band) {
            $system->bands()->create([
                'code' => strtoupper(trim((string) $band['code'])),
                'description' => $band['description'] ?? null,
                'min_score' => (string) $band['min_score'],
                'max_score' => (string) $band['max_score'],
                'remark' => $band['remark'] ?? null,
                'grade_point' => isset($band['grade_point']) && $band['grade_point'] !== '' ? (string) $band['grade_point'] : null,
                'sort_order' => $i + 1,
                'is_pass' => filter_var($band['is_pass'], FILTER_VALIDATE_BOOLEAN),
            ]);
        }
    }

    private function setDefault(GradingSystem $system): void
    {
        GradingSystem::query()->where('is_default', true)->whereKeyNot($system->getKey())->get()
            ->each(fn (GradingSystem $other) => $other->forceFill(['is_default' => false])->save());
        $system->forceFill(['is_default' => true])->save();
    }

    private function assertNameFree(string $name, ?GradingSystem $system): void
    {
        $taken = GradingSystem::query()->where('name', trim($name))
            ->when($system !== null, fn ($q) => $q->whereKeyNot($system->getKey()))->exists();

        if ($taken) {
            throw ValidationException::withMessages(['name' => 'Another grading system already has this name.']);
        }
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     */
    private function guarded(\Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'That conflicts with another grading system of this school. Refresh and try again.']);
        }
    }

    private function authorize(User $actor): void
    {
        $this->context->schoolOrFail();

        if (! $actor->hasPermissionTo(Permission::SchoolSettingsManage->value)) {
            throw new AuthorizationException('You do not have permission to manage grading.');
        }
    }
}

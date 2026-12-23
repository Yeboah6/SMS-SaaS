<?php

namespace App\Services\Academic;

use App\Enums\AcademicStatus;
use App\Enums\Permission;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Tenancy\SchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Academic years and their terms for the current school. A school chooses its own calendar: any number of terms
 * (semesters, trimesters ...) with its own names, codes and dates. The current year or term is the one with status
 * `active`; the database allows at most one of each per school. Future years stay `planned` until made current.
 */
class AcademicCalendarService
{
    public const MAX_TERMS = 12;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:50'],
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9\/_-]+$/'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d'],
            'make_current' => ['sometimes', 'boolean'],
            'terms' => ['required', 'array', 'min:1', 'max:'.self::MAX_TERMS],
            'terms.*.id' => ['nullable', 'integer'],
            'terms.*.name' => ['required', 'string', 'max:50'],
            'terms.*.code' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9\/_-]+$/'],
            'terms.*.sequence' => ['required', 'integer', 'between:1,'.self::MAX_TERMS],
            'terms.*.start_date' => ['required', 'date_format:Y-m-d'],
            'terms.*.end_date' => ['required', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data  validated with rules()
     */
    public function create(User $actor, array $data): AcademicYear
    {
        $this->authorize($actor);
        $this->validateCalendar($data, null);

        $year = $this->guarded(fn () => DB::transaction(function () use ($data): AcademicYear {
            $year = AcademicYear::create([
                'name' => trim($data['name']),
                'code' => strtoupper(trim($data['code'])),
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
                'status' => AcademicStatus::Planned,
            ]);

            foreach ($data['terms'] as $term) {
                $year->terms()->create($this->termAttributes($term) + ['status' => AcademicStatus::Planned]);
            }

            return $year;
        }));

        $this->audit->record('academic_year.created', $year, ['name' => $year->name, 'code' => $year->code, 'terms' => count($data['terms'])], null, $actor);

        if (! empty($data['make_current'])) {
            $this->activate($actor, $year);
        }

        return $year->refresh();
    }

    /**
     * Updates a year and its terms. Terms missing from the list are removed only while still planned; current and
     * closed terms are part of the school's history and cannot be removed.
     *
     * @param  array<string, mixed>  $data  validated with rules()
     */
    public function update(User $actor, AcademicYear $year, array $data): AcademicYear
    {
        $this->authorize($actor);
        $this->validateCalendar($data, $year);

        $this->guarded(fn () => DB::transaction(function () use ($year, $data, $actor): void {
            $year = AcademicYear::query()->whereKey($year->getKey())->lockForUpdate()->firstOrFail();
            $year->fill([
                'name' => trim($data['name']),
                'code' => strtoupper(trim($data['code'])),
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
            ]);
            $changed = array_keys($year->getDirty());
            $year->save();

            $existing = $year->terms()->get()->keyBy('id');
            $kept = collect($data['terms'])->pluck('id')->filter()->map(fn ($id) => (int) $id);

            foreach ($kept as $id) {
                if (! $existing->has($id)) {
                    throw ValidationException::withMessages(['terms' => 'A term does not belong to this academic year.']);
                }
            }

            foreach ($existing->except($kept->all()) as $term) {
                if ($term->status !== AcademicStatus::Planned) {
                    throw ValidationException::withMessages(['terms' => "{$term->name} is {$term->status->value} and cannot be removed."]);
                }

                $term->delete();
                $changed[] = "term:{$term->code}:removed";
            }

            // Move kept terms out of the way first, so reordering never collides with the unique sequence.
            foreach ($existing->only($kept->all()) as $term) {
                $term->forceFill(['term_number' => $term->term_number + 100])->save();
            }

            foreach ($data['terms'] as $input) {
                $term = isset($input['id']) ? $existing[(int) $input['id']] : null;

                if ($term === null) {
                    $year->terms()->create($this->termAttributes($input) + ['status' => AcademicStatus::Planned]);
                    $changed[] = 'term:'.strtoupper($input['code']).':added';

                    continue;
                }

                $term->fill($this->termAttributes($input));

                if ($term->isDirty(['name', 'code', 'start_date', 'end_date'])) {
                    $changed[] = "term:{$term->code}:updated";
                }

                $term->save();
            }

            $this->audit->record('academic_year.updated', $year, ['fields' => $changed], null, $actor);
        }));

        return $year->refresh();
    }

    /** Makes a planned year the current one. Refused while another year is current: close that year first. */
    public function activate(User $actor, AcademicYear $year): AcademicYear
    {
        $this->authorize($actor);

        $this->guarded(fn () => DB::transaction(function () use ($year): void {
            $locked = AcademicYear::query()->whereKey($year->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== AcademicStatus::Planned) {
                throw ValidationException::withMessages(['status' => 'Only a planned academic year can be made current.']);
            }

            $current = AcademicYear::query()->active()->first();

            if ($current !== null) {
                throw ValidationException::withMessages(['status' => "{$current->name} is the current academic year. Close it first."]);
            }

            $locked->forceFill(['status' => AcademicStatus::Active])->save();
        }));

        $this->audit->record('academic_year.activated', $year, ['name' => $year->name], null, $actor);

        return $year->refresh();
    }

    /** Closes a year (and its current term). Closed years are kept as academic history. */
    public function close(User $actor, AcademicYear $year): AcademicYear
    {
        $this->authorize($actor);

        DB::transaction(function () use ($year): void {
            $locked = AcademicYear::query()->whereKey($year->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== AcademicStatus::Active) {
                throw ValidationException::withMessages(['status' => 'Only the current academic year can be closed.']);
            }

            $locked->terms()->where('status', AcademicStatus::Active->value)->get()
                ->each(fn (AcademicTerm $term) => $term->forceFill(['status' => AcademicStatus::Closed, 'closed_at' => now()])->save());
            $locked->forceFill(['status' => AcademicStatus::Closed, 'closed_at' => now()])->save();
        });

        $this->audit->record('academic_year.closed', $year, ['name' => $year->name], null, $actor);

        return $year->refresh();
    }

    /** Makes a planned term of the current year the current term. Refused while another term is current. */
    public function activateTerm(User $actor, AcademicTerm $term): AcademicTerm
    {
        $this->authorize($actor);

        $this->guarded(fn () => DB::transaction(function () use ($term): void {
            $locked = AcademicTerm::query()->whereKey($term->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== AcademicStatus::Planned) {
                throw ValidationException::withMessages(['status' => 'Only a planned term can be made current.']);
            }

            if ($locked->academicYear->status !== AcademicStatus::Active) {
                throw ValidationException::withMessages(['status' => 'Make the academic year current before one of its terms.']);
            }

            $current = AcademicTerm::query()->active()->first();

            if ($current !== null) {
                throw ValidationException::withMessages(['status' => "{$current->name} is the current term. Close it first."]);
            }

            $locked->forceFill(['status' => AcademicStatus::Active])->save();
        }));

        $this->audit->record('academic_term.activated', $term, ['name' => $term->name, 'academic_year_id' => $term->academic_year_id], null, $actor);

        return $term->refresh();
    }

    public function closeTerm(User $actor, AcademicTerm $term): AcademicTerm
    {
        $this->authorize($actor);

        DB::transaction(function () use ($term): void {
            $locked = AcademicTerm::query()->whereKey($term->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== AcademicStatus::Active) {
                throw ValidationException::withMessages(['status' => 'Only the current term can be closed.']);
            }

            $locked->forceFill(['status' => AcademicStatus::Closed, 'closed_at' => now()])->save();
        });

        $this->audit->record('academic_term.closed', $term, ['name' => $term->name, 'academic_year_id' => $term->academic_year_id], null, $actor);

        return $term->refresh();
    }

    /** True when the school has at least one academic year with at least one term (an onboarding requirement). */
    public function hasCalendar(): bool
    {
        return AcademicYear::query()->whereIn('status', [AcademicStatus::Planned->value, AcademicStatus::Active->value])->whereHas('terms')->exists();
    }

    /**
     * Date rules that a form validator cannot express: order, overlap with the school's other years, terms inside
     * their year and not overlapping each other, unique codes and sequences.
     *
     * @param  array<string, mixed>  $data
     */
    private function validateCalendar(array $data, ?AcademicYear $year): void
    {
        $errors = [];
        $start = CarbonImmutable::parse($data['start_date']);
        $end = CarbonImmutable::parse($data['end_date']);

        if ($end->lessThanOrEqualTo($start)) {
            $errors['end_date'] = 'The academic year must end after it starts.';
        }

        if ($year !== null && $year->status === AcademicStatus::Closed) {
            $errors['status'] = 'A closed academic year cannot be changed.';
        }

        $code = strtoupper(trim($data['code']));
        $others = AcademicYear::query()->when($year !== null, fn ($q) => $q->whereKeyNot($year->getKey()))->get();

        if ($others->contains(fn (AcademicYear $other): bool => strcasecmp((string) $other->code, $code) === 0)) {
            $errors['code'] = 'Another academic year already uses this code.';
        }

        if ($others->contains(fn (AcademicYear $other): bool => strcasecmp($other->name, trim($data['name'])) === 0)) {
            $errors['name'] = 'Another academic year already has this name.';
        }

        $overlap = $others->first(fn (AcademicYear $other): bool => $other->start_date->lte($end) && $start->lte($other->end_date));

        if ($overlap !== null && ! isset($errors['end_date'])) {
            $errors['start_date'] = "These dates overlap {$overlap->name}.";
        }

        $terms = array_values($data['terms']);

        if (count(array_unique(array_map(fn ($t) => strtoupper(trim($t['code'])), $terms))) !== count($terms)) {
            $errors['terms'] = 'Each term needs its own code.';
        }

        if (count(array_unique(array_map(fn ($t) => (int) $t['sequence'], $terms))) !== count($terms)) {
            $errors['terms'] = 'Each term needs its own sequence number.';
        }

        $ranges = [];

        foreach ($terms as $i => $term) {
            $termStart = CarbonImmutable::parse($term['start_date']);
            $termEnd = CarbonImmutable::parse($term['end_date']);

            if ($termEnd->lessThanOrEqualTo($termStart)) {
                $errors["terms.{$i}.end_date"] = 'The term must end after it starts.';
            } elseif ($termStart->lt($start) || $termEnd->gt($end)) {
                $errors["terms.{$i}.start_date"] = 'The term must fall within the academic year.';
            }

            foreach ($ranges as [$j, $otherStart, $otherEnd]) {
                if ($termStart->lte($otherEnd) && $otherStart->lte($termEnd)) {
                    $errors["terms.{$i}.start_date"] ??= 'This term overlaps '.($terms[$j]['name'] ?? 'another term').'.';
                }
            }

            $ranges[] = [$i, $termStart, $termEnd];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  array<string, mixed>  $term
     * @return array<string, mixed>
     */
    private function termAttributes(array $term): array
    {
        return [
            'name' => trim($term['name']),
            'code' => strtoupper(trim($term['code'])),
            'term_number' => (int) $term['sequence'],
            'start_date' => $term['start_date'],
            'end_date' => $term['end_date'],
        ];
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
            throw ValidationException::withMessages(['code' => 'That conflicts with another academic year or term of this school. Refresh and try again.']);
        }
    }

    private function authorize(User $actor): void
    {
        $this->context->schoolOrFail();

        if (! $actor->hasPermissionTo(Permission::SchoolSettingsManage->value)) {
            throw new AuthorizationException('You do not have permission to manage the academic calendar.');
        }
    }
}

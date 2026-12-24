<?php

namespace App\Http\Controllers\School\Concerns;

use App\Enums\AcademicStatus;
use App\Enums\People\EmploymentStatus;
use App\Enums\People\RecordStatus;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Academic\Subject;
use App\Models\People\StaffMember;
use App\Services\Academic\TeacherScope;
use Carbon\CarbonImmutable;

/**
 * Select options shared by the academic pages. Ids are the school-scoped internal ids the services look up again
 * through school-scoped models, so an id of another school is never found.
 */
trait PresentsAcademics
{
    /**
     * Active classes with their active streams, limited to the user's classes when a scope is given.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function classOptions(?TeacherScope $scope = null): array
    {
        $ids = $scope?->classIds();

        return SchoolClass::query()->where('status', RecordStatus::Active->value)
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids ?: [0]))
            ->with(['streams' => fn ($q) => $q->where('status', RecordStatus::Active->value)->orderBy('name')])
            ->orderBy('level')->orderBy('name')->get()
            ->map(fn (SchoolClass $c) => [
                'value' => (string) $c->getKey(),
                'label' => $c->name,
                'streams' => $c->streams->map(fn (ClassStream $s) => ['value' => (string) $s->getKey(), 'label' => $s->name])->values()->all(),
            ])->values()->all();
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    protected function subjectOptions(): array
    {
        return Subject::query()->where('status', RecordStatus::Active->value)->orderBy('name')->get(['id', 'name', 'code'])
            ->map(fn (Subject $s) => ['value' => (string) $s->getKey(), 'label' => $s->name])->values()->all();
    }

    /**
     * Subjects per class (class id => subject options), for forms that pick a class then a subject.
     *
     * @return array<string, array<int, array{value: string, label: string}>>
     */
    protected function classSubjects(): array
    {
        return SchoolClass::query()->where('status', RecordStatus::Active->value)
            ->with(['subjects' => fn ($q) => $q->where('subjects.status', RecordStatus::Active->value)->orderBy('name')])
            ->get()
            ->mapWithKeys(fn (SchoolClass $c) => [(string) $c->getKey() => $c->subjects->map(fn (Subject $s) => ['value' => (string) $s->getKey(), 'label' => $s->name])->values()->all()])
            ->all();
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    protected function teacherOptions(): array
    {
        return StaffMember::query()->teachers()->where('employment_status', EmploymentStatus::Active->value)
            ->orderBy('last_name')->orderBy('first_name')->get(['id', 'first_name', 'middle_name', 'last_name', 'staff_number'])
            ->map(fn (StaffMember $s) => ['value' => (string) $s->getKey(), 'label' => $s->full_name.' ('.$s->staff_number.')'])->values()->all();
    }

    /**
     * Academic years, newest first, with their terms.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function yearOptions(): array
    {
        return AcademicYear::query()->with(['terms' => fn ($q) => $q->orderBy('term_number')])->orderByDesc('start_date')->get()
            ->map(fn (AcademicYear $y) => [
                'value' => (string) $y->getKey(),
                'label' => $y->name,
                'status' => $y->status->value,
                'startDate' => $y->start_date->toDateString(),
                'endDate' => $y->end_date->toDateString(),
                'terms' => $y->terms->map(fn (AcademicTerm $t) => $this->termOption($t))->values()->all(),
            ])->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    protected function termOption(AcademicTerm $term): array
    {
        return [
            'value' => (string) $term->getKey(),
            'label' => $term->name,
            'status' => $term->status->value,
            'startDate' => $term->start_date->toDateString(),
            'endDate' => $term->end_date->toDateString(),
        ];
    }

    /** The term containing today, else the active term, else the most recent term that has started. */
    protected function currentTerm(): ?AcademicTerm
    {
        $today = CarbonImmutable::today()->toDateString();

        return AcademicTerm::query()->where('start_date', '<=', $today)->where('end_date', '>=', $today)->first()
            ?? AcademicTerm::query()->where('status', AcademicStatus::Active->value)->first()
            ?? AcademicTerm::query()->where('start_date', '<=', $today)->orderByDesc('start_date')->first()
            ?? AcademicTerm::query()->orderBy('start_date')->first();
    }
}

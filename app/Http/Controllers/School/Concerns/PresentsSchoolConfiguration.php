<?php

namespace App\Http\Controllers\School\Concerns;

use App\Enums\DomainType;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\GradingBand;
use App\Models\Academic\GradingSystem;
use App\Models\Platform\School;
use App\Models\Platform\SchoolDomain;

/** Page data shared by the onboarding wizard and the school settings pages. Current school only. */
trait PresentsSchoolConfiguration
{
    /**
     * @return array<int, array<string, mixed>>
     */
    protected function academicYears(): array
    {
        return AcademicYear::query()->with('terms')->orderByDesc('start_date')->get()->map(fn (AcademicYear $year) => $this->academicYear($year))->all();
    }

    /**
     * @return array<string, mixed>
     */
    protected function academicYear(AcademicYear $year): array
    {
        $year->loadMissing('terms');
        $today = now()->toDateString();

        return [
            'id' => $year->getKey(),
            'isCurrent' => $year->start_date->toDateString() <= $today && $year->end_date->toDateString() >= $today,
            'name' => $year->name,
            'code' => $year->code,
            'startDate' => $year->start_date->toDateString(),
            'endDate' => $year->end_date->toDateString(),
            'status' => $year->status->value,
            'terms' => $year->terms->map(fn (AcademicTerm $term): array => [
                'id' => $term->getKey(),
                'name' => $term->name,
                'code' => $term->code,
                'sequence' => $term->term_number,
                'startDate' => $term->start_date->toDateString(),
                'endDate' => $term->end_date->toDateString(),
                'status' => $term->status->value,
                'isCurrent' => $term->start_date->toDateString() <= $today && $term->end_date->toDateString() >= $today,
            ])->values()->all(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function gradingSystems(): array
    {
        return GradingSystem::query()->with('bands')->orderByDesc('is_default')->orderBy('name')->get()->map(fn (GradingSystem $s) => $this->gradingSystem($s))->all();
    }

    /**
     * @return array<string, mixed>
     */
    protected function gradingSystem(GradingSystem $system): array
    {
        $system->loadMissing('bands');

        return [
            'publicId' => $system->public_id,
            'name' => $system->name,
            'description' => $system->description,
            'isDefault' => $system->is_default,
            'isActive' => $system->is_active,
            'bands' => $system->bands->map(fn (GradingBand $band): array => [
                'code' => $band->code,
                'description' => $band->description,
                'minScore' => (string) $band->min_score,
                'maxScore' => (string) $band->max_score,
                'remark' => $band->remark,
                'gradePoint' => $band->grade_point === null ? null : (string) $band->grade_point,
                'isPass' => $band->is_pass,
            ])->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function domainSummary(School $school): array
    {
        $suffix = (string) config('tenancy.school_domain_suffix');
        $domains = SchoolDomain::query()->where('school_id', $school->getKey())->orderByDesc('is_primary')->orderBy('domain')->get();
        $primary = $domains->first(fn (SchoolDomain $d): bool => $d->is_primary);

        return [
            'host' => $primary?->domain,
            'subdomain' => $primary !== null && $primary->type === DomainType::Subdomain ? substr($primary->domain, 0, -strlen('.'.$suffix)) : null,
            'suffix' => $suffix,
            'code' => $school->code,
            'previous' => $domains->reject(fn (SchoolDomain $d): bool => $d->is_primary)->map(fn (SchoolDomain $d): array => ['host' => $d->domain, 'active' => $d->is_active])->values()->all(),
        ];
    }
}

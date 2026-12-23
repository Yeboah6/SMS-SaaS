<?php

namespace App\Models\Concerns;

use App\Exceptions\Tenancy\MissingSchoolContextException;
use App\Exceptions\Tenancy\TenantViolationException;
use App\Models\Platform\School;
use App\Models\Scopes\SchoolScope;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Marks a model as school-owned. Add it to every model whose table has `school_id`, and keep
 * `school_id` out of the model's #[Fillable] list.
 *
 * - Reads are limited to the current school (see SchoolScope).
 * - `school_id` is taken from the server-side school context when a record is created.
 * - `school_id` can never be changed afterwards.
 */
trait BelongsToSchool
{
    public static function bootBelongsToSchool(): void
    {
        static::addGlobalScope(new SchoolScope);

        static::creating(function (Model $model): void {
            $context = app(SchoolContext::class);
            $supplied = $model->getAttributes()['school_id'] ?? null;

            if ($context->hasSchool()) {
                if ($supplied !== null && (int) $supplied !== $context->id()) {
                    throw new TenantViolationException('Cannot create a record for another school.');
                }

                $model->setAttribute('school_id', $context->id());

                return;
            }

            if ($supplied === null) {
                throw MissingSchoolContextException::required($model::class.' creation');
            }
        });

        static::updating(function (Model $model): void {
            if ($model->isDirty('school_id')) {
                throw new TenantViolationException('School ownership cannot be changed.');
            }
        });
    }

    /**
     * Explicit cross-school access for platform operations. Refused while a school context is active
     * unless the requested school is that same school.
     */
    public function scopeForSchool(Builder $query, School|int $school): Builder
    {
        $id = $school instanceof School ? $school->getKey() : $school;
        $context = app(SchoolContext::class);

        if ($context->hasSchool() && $context->id() !== (int) $id) {
            throw new TenantViolationException('Cannot query another school.');
        }

        return $query->withoutGlobalScope(SchoolScope::class)->where($query->getModel()->qualifyColumn('school_id'), $id);
    }

    /** Removes the school restriction. Only available outside a school context. */
    public function scopeWithoutSchoolScope(Builder $query): Builder
    {
        if (app(SchoolContext::class)->hasSchool()) {
            throw new TenantViolationException('The school restriction cannot be removed inside a school context.');
        }

        return $query->withoutGlobalScope(SchoolScope::class);
    }
}

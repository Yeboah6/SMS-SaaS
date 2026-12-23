<?php

namespace App\Models\Scopes;

use App\Exceptions\Tenancy\MissingSchoolContextException;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Restricts school-owned models to the current school. Fails closed: with no declared context the query
 * is refused instead of silently returning every school's rows.
 */
class SchoolScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $context = app(SchoolContext::class);

        if ($context->hasSchool()) {
            $builder->where($model->qualifyColumn('school_id'), $context->id());

            return;
        }

        if ($context->isPlatform()) {
            return;
        }

        throw MissingSchoolContextException::required($model::class.' queries');
    }
}

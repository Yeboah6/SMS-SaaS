<?php

namespace App\Jobs\Middleware;

use App\Enums\SchoolStatus;
use App\Exceptions\Tenancy\MissingSchoolContextException;
use App\Models\Platform\School;
use App\Services\Tenancy\SchoolContext;
use Closure;

/**
 * Job middleware: runs a tenant-aware job inside the school captured at dispatch time and always
 * leaves the worker with a clean context afterwards.
 */
class RestoreSchoolContext
{
    public function handle(object $job, Closure $next): mixed
    {
        $context = app(SchoolContext::class);
        $schoolId = $job->schoolId ?? null;

        if ($schoolId === null) {
            if ($job->requiresSchool()) {
                throw MissingSchoolContextException::required($job::class);
            }

            return $context->runAsPlatform(fn () => $next($job));
        }

        $school = School::query()->find($schoolId);

        if ($school === null) {
            throw MissingSchoolContextException::required($job::class.' (school no longer exists)');
        }

        if (! in_array($school->status, [SchoolStatus::Active, SchoolStatus::Onboarding], true)) {
            if (method_exists($job, 'delete')) {
                $job->delete();
            }

            return null;
        }

        return $context->runAs($school, fn () => $next($job));
    }
}

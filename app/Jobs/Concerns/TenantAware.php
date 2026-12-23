<?php

namespace App\Jobs\Concerns;

use App\Exceptions\Tenancy\MissingSchoolContextException;
use App\Jobs\Middleware\RestoreSchoolContext;
use App\Services\Tenancy\SchoolContext;

/**
 * Use in queued jobs that work with school data. Call captureSchoolContext() in the constructor:
 * the school id travels with the job and the worker restores the context before handle() runs.
 * Jobs that define their own middleware() must include RestoreSchoolContext.
 */
trait TenantAware
{
    public ?int $schoolId = null;

    protected function captureSchoolContext(): void
    {
        $this->schoolId = app(SchoolContext::class)->id();

        if ($this->schoolId === null && $this->requiresSchool()) {
            throw MissingSchoolContextException::required(static::class.' dispatch');
        }
    }

    /** Platform-level jobs override this to return false and run in the platform context. */
    public function requiresSchool(): bool
    {
        return true;
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [new RestoreSchoolContext];
    }
}

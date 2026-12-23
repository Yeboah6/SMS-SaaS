<?php

namespace App\Services\Tenancy;

use App\Exceptions\Tenancy\MissingSchoolContextException;
use App\Models\Platform\School;
use Closure;

/**
 * The tenant of the current request or job. Registered with the container as a scoped service, so every
 * request and every queued job gets its own instance. It must never be held in a static property.
 */
class SchoolContext
{
    private ?School $school = null;

    private bool $platform = false;

    private ?Closure $listener = null;

    /**
     * Registers a callback told about every change of context (school id or null, platform flag).
     * The authorization layer uses it to keep its team id in step with the tenant.
     *
     * @param  Closure(?int, bool): void  $listener
     */
    public function onChange(Closure $listener): void
    {
        $this->listener = $listener;
    }

    private function changed(): void
    {
        if ($this->listener !== null) {
            ($this->listener)($this->school?->getKey(), $this->platform);
        }
    }

    public function school(): ?School
    {
        return $this->school;
    }

    public function schoolOrFail(): School
    {
        return $this->school ?? throw MissingSchoolContextException::required();
    }

    public function id(): ?int
    {
        return $this->school?->getKey();
    }

    public function idOrFail(): int
    {
        return $this->schoolOrFail()->getKey();
    }

    public function hasSchool(): bool
    {
        return $this->school !== null;
    }

    /** True for central platform requests and explicit platform operations. */
    public function isPlatform(): bool
    {
        return $this->platform && $this->school === null;
    }

    /** True when neither a school nor the platform has been declared. */
    public function isUnset(): bool
    {
        return $this->school === null && ! $this->platform;
    }

    public function set(School $school): void
    {
        $this->school = $school;
        $this->platform = false;
        $this->changed();
    }

    public function markPlatform(): void
    {
        $this->school = null;
        $this->platform = true;
        $this->changed();
    }

    public function clear(): void
    {
        $this->school = null;
        $this->platform = false;
        $this->changed();
    }

    /**
     * Runs the callback inside a school and restores the previous state afterwards, even when it throws.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runAs(School $school, Closure $callback): mixed
    {
        return $this->preserving(function () use ($school, $callback) {
            $this->set($school);

            return $callback();
        });
    }

    /**
     * Runs the callback as an explicit platform operation (cross-school access) and restores the previous state.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runAsPlatform(Closure $callback): mixed
    {
        return $this->preserving(function () use ($callback) {
            $this->markPlatform();

            return $callback();
        });
    }

    private function preserving(Closure $callback): mixed
    {
        $school = $this->school;
        $platform = $this->platform;

        try {
            return $callback();
        } finally {
            $this->school = $school;
            $this->platform = $platform;
            $this->changed();
        }
    }
}

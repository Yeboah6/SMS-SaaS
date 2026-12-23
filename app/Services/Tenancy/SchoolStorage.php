<?php

namespace App\Services\Tenancy;

use App\Enums\SchoolFileCategory;
use App\Exceptions\Tenancy\TenantViolationException;
use App\Models\Platform\School;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * Builds and checks per-school storage paths: schools/{school_id}/{category}/{file}.
 * Files live on a private disk and are only ever served through an authorised controller.
 */
class SchoolStorage
{
    public function __construct(private readonly SchoolContext $context) {}

    public function disk(): Filesystem
    {
        return Storage::disk((string) config('tenancy.storage.disk'));
    }

    public function root(School|int|null $school = null): string
    {
        return 'schools/'.$this->schoolId($school);
    }

    public function directory(SchoolFileCategory $category, School|int|null $school = null): string
    {
        return $this->root($school).'/'.$category->value;
    }

    public function path(SchoolFileCategory $category, string $filename, School|int|null $school = null): string
    {
        return $this->directory($category, $school).'/'.$this->safeFilename($filename);
    }

    /**
     * Throws unless the path lies inside the current school's storage root.
     */
    public function assertOwned(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        $root = $this->root().'/';

        if (! str_starts_with($normalized, $root) || str_contains($normalized, '..') || str_contains($normalized, "\0")) {
            throw new TenantViolationException('That file does not belong to this school.');
        }

        return $normalized;
    }

    private function schoolId(School|int|null $school): int
    {
        if ($school instanceof School) {
            $id = $school->getKey();
        } else {
            $id = $school ?? $this->context->idOrFail();
        }

        if ($this->context->hasSchool() && $id !== $this->context->id()) {
            throw new TenantViolationException('Cannot build storage paths for another school.');
        }

        return (int) $id;
    }

    private function safeFilename(string $filename): string
    {
        $filename = trim($filename);

        if ($filename === '' || str_contains($filename, '/') || str_contains($filename, '\\') || str_contains($filename, "\0") || str_contains($filename, '..')) {
            throw new InvalidArgumentException('Invalid file name.');
        }

        return $filename;
    }
}

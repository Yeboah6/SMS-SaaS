<?php

namespace App\Console\Commands;

use App\Enums\Storage\StorageCategory;
use App\Models\Platform\School;
use App\Services\Storage\SchoolStorageUsage;
use App\Services\Tenancy\SchoolContext;
use App\Services\Tenancy\SchoolStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Phase 13. Records the files each school already has on disk (uploaded before storage usage was tracked), so they
 * count towards its storage. Reads only the school's own folder (schools/{id}/ on the school disk, and its logo folder
 * on the logo disk), never moves or deletes anything, and records each file once: safe to run again.
 */
class ScanSchoolStorage extends Command
{
    protected $signature = 'storage:scan {--school= : Only this school (id)}';

    protected $description = 'Record existing school files in the storage usage.';

    public function handle(SchoolContext $context, SchoolStorage $storage, SchoolStorageUsage $usage): int
    {
        $schools = $context->runAsPlatform(fn () => School::query()->when($this->option('school'), fn ($q, $id) => $q->whereKey((int) $id))->orderBy('id')->get());
        $total = 0;

        foreach ($schools as $school) {
            $added = $context->runAs($school, function () use ($school, $storage, $usage) {
                $added = 0;
                $root = $storage->root($school);
                $disks = array_unique([(string) config('tenancy.storage.disk'), (string) config('tenancy.storage.logo_disk')]);

                foreach ($disks as $diskName) {
                    $disk = Storage::disk($diskName);

                    foreach ($disk->allFiles($root) as $path) {
                        $category = $this->category($path, $root);

                        // The logo disk is only read for logos; the school disk for everything else.
                        if (($diskName === config('tenancy.storage.logo_disk')) !== ($category === StorageCategory::Branding)
                            && config('tenancy.storage.logo_disk') !== config('tenancy.storage.disk')) {
                            continue;
                        }

                        $added += $usage->register($school, $diskName, $path, $category, (int) $disk->size($path)) ? 1 : 0;
                    }
                }

                return $added;
            });

            $this->line("{$school->id} {$school->slug}: {$added} file(s) recorded");
            $total += $added;
        }

        $this->info("Recorded {$total} file(s).");

        return self::SUCCESS;
    }

    private function category(string $path, string $root): StorageCategory
    {
        $relative = substr($path, strlen($root) + 1);

        return match (true) {
            str_starts_with($relative, 'logos/') => StorageCategory::Branding,
            (bool) preg_match('#^(students|staff)/[^/]+/photo/#', $relative) => StorageCategory::Photos,
            (bool) preg_match('#^students/[^/]+/notes/#', $relative) => StorageCategory::Notes,
            (bool) preg_match('#^students/[^/]+/documents/#', $relative) => StorageCategory::StudentDocuments,
            (bool) preg_match('#^staff/[^/]+/documents/#', $relative) => StorageCategory::StaffDocuments,
            str_starts_with($relative, 'documents/finance/') => StorageCategory::Finance,
            str_starts_with($relative, 'documents/inventory/') => StorageCategory::Inventory,
            str_starts_with($relative, 'documents/imports/') => StorageCategory::Imports,
            default => StorageCategory::Other,
        };
    }
}

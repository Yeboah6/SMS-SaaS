<?php

namespace App\Services\Storage;

use App\Enums\Storage\StorageCategory;
use App\Enums\Subscriptions\AddonType;
use App\Exceptions\Tenancy\TenantViolationException;
use App\Models\Platform\School;
use App\Models\Storage\StoredFile;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionAddon;
use App\Models\User;
use App\Services\Subscriptions\EntitlementService;
use App\Services\Tenancy\SchoolContext;
use App\Services\Tenancy\SchoolStorage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Phase 13. A school's storage usage and quota, on top of the existing per-school storage paths (SchoolStorage). Every
 * service that stores a school file calls store() instead of writing to the disk itself, and delete() to remove one.
 *
 * Quota (bytes):
 * - with a subscription that grants access (trial, active, grace): the plan's storage (or the school's negotiated
 *   storage) plus active storage add-ons (EntitlementService). A trial uses the storage of the plan it was started on;
 * - with a subscription that no longer grants access: the plan's own storage only (add-ons ended with the period);
 *   files are kept and stay available;
 * - Phase 13.1: no storage configured for the plan (and none negotiated), or no subscription at all: NOT CONFIGURED,
 *   never unlimited. New uploads are refused with an explanation until the platform sets the plan's storage; usage is
 *   still recorded, and existing files can still be opened and downloaded. Storage add-ons never turn an unconfigured
 *   plan into a quota (they add to a configured one).
 *
 * Enforcement: the file is written first, then, with the school row locked, usage plus the new file (minus the file it
 * replaces) is compared with the quota and the file recorded, or removed again and refused. Concurrent uploads of one
 * school are therefore checked one after another and can never pass the quota together. A file (disk + path) is
 * recorded once. Usage goes down only when the file itself is deleted, not when a record is hidden or archived.
 */
class SchoolStorageUsage
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly SchoolStorage $storage,
        private readonly EntitlementService $entitlements,
    ) {}

    /**
     * Stores an uploaded file in the school's storage and records it. Returns the path.
     *
     * @throws ValidationException when the school's storage is full or the file could not be written
     */
    public function store(StorageCategory $category, string $directory, UploadedFile $file, string $name, ?User $actor = null, ?string $replaces = null, ?Model $owner = null, ?string $disk = null, string $field = 'file'): string
    {
        $school = $this->context->schoolOrFail();
        $disk ??= (string) config('tenancy.storage.disk');
        $size = (int) $file->getSize();
        $this->storage->assertOwned($directory.'/');

        // Refuse early when it clearly cannot fit; checked again under the lock below.
        $this->assertRoom($school, $size, $replaces, $disk, $field);

        $path = Storage::disk($disk)->putFileAs($directory, $file, $name);

        if ($path === false) {
            throw ValidationException::withMessages([$field => 'The file could not be stored. Try again.']);
        }

        try {
            DB::transaction(function () use ($school, $category, $path, $size, $actor, $replaces, $owner, $disk, $field) {
                DB::table('schools')->where('id', $school->getKey())->lockForUpdate()->first(['id']);
                $this->assertRoom($school, $size, $replaces, $disk, $field);
                $this->record($school, $disk, $path, $category, $size, $owner, $actor);
            });
        } catch (Throwable $e) {
            Storage::disk($disk)->delete($path);

            throw $e;
        }

        return $path;
    }

    /** Deletes a school file from the disk and closes its record (usage goes down). */
    public function delete(string $path, ?User $actor = null, ?string $disk = null): void
    {
        $disk ??= (string) config('tenancy.storage.disk');
        $path = $this->storage->assertOwned($path);
        Storage::disk($disk)->delete($path);

        StoredFile::query()->where('disk', $disk)->where('path_hash', hash('sha256', $path))->whereNull('deleted_at')
            ->update(['deleted_at' => now(), 'deleted_by' => $actor?->getKey(), 'updated_at' => now()]);
    }

    /**
     * Records a file that is already on the disk (storage:scan), once. Returns false when it was recorded before.
     */
    public function register(School $school, string $disk, string $path, StorageCategory $category, int $size, ?Model $owner = null, ?User $actor = null): bool
    {
        return $this->context->runAs($school, function () use ($school, $disk, $path, $category, $size, $owner, $actor) {
            if (StoredFile::query()->where('disk', $disk)->where('path_hash', hash('sha256', $path))->exists()) {
                return false;
            }

            $this->record($school, $disk, $path, $category, $size, $owner, $actor);

            return true;
        });
    }

    public const NO_SUBSCRIPTION = 'This school has no subscription yet, so no storage allowance is configured. New uploads are paused until the school has a plan with storage. Existing files are still available.';

    public const NOT_CONFIGURED = 'The storage allowance of this school\'s plan has not been configured yet. New uploads are paused until the platform sets it. Existing files are still available.';

    /** Bytes the school may use, or null when no storage allowance is configured (new uploads are then refused). */
    public function quotaBytes(School $school): ?int
    {
        $this->guard($school);
        $subscription = SchoolSubscription::query()->forSchool($school)->with('plan')->first();
        $base = $subscription?->baseStorageMb();

        // Not configured is never unlimited, and storage add-ons cannot make it configured: they add to a base.
        if ($subscription === null || $base === null) {
            return null;
        }

        $mb = $this->entitlements->grantsAccess($subscription)
            ? ($this->entitlements->fromSubscription($subscription)->storageQuotaMb() ?? $base)
            : $base;

        return $mb * 1024 * 1024;
    }

    /** Why the school has no storage allowance (shown on refused uploads and the storage pages), or null when it has one. */
    public function notConfiguredReason(School $school): ?string
    {
        $this->guard($school);
        $subscription = SchoolSubscription::query()->forSchool($school)->with('plan')->first();

        return match (true) {
            $subscription === null => self::NO_SUBSCRIPTION,
            $subscription->baseStorageMb() === null => self::NOT_CONFIGURED,
            default => null,
        };
    }

    public function usedBytes(School $school): int
    {
        $this->guard($school);

        return (int) StoredFile::query()->forSchool($school)->current()->sum('size_bytes');
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(School $school): array
    {
        $this->guard($school);
        $quota = $this->quotaBytes($school);
        $used = $this->usedBytes($school);
        $byCategory = StoredFile::query()->forSchool($school)->current()->selectRaw('category, COUNT(*) as files, SUM(size_bytes) as bytes')
            ->groupBy('category')->get()->keyBy('category');
        $subscription = SchoolSubscription::query()->forSchool($school)->with('plan')->first();
        $percent = $quota ? (int) min(100, floor($used * 100 / max(1, $quota))) : null;

        return [
            'quotaBytes' => $quota,
            'usedBytes' => $used,
            'availableBytes' => $quota === null ? null : max(0, $quota - $used),
            'percent' => $percent,
            'state' => $quota === null ? 'not_configured' : ($used >= $quota ? 'full' : ($percent >= (int) config('subscriptions.storage.warning_percent', 90) ? 'warning' : 'ok')),
            'configured' => $quota !== null,
            'notice' => $quota === null ? $this->notConfiguredReason($school) : null,
            'subscriptionActive' => $subscription !== null && $this->entitlements->grantsAccess($subscription),
            'baseMb' => $subscription?->baseStorageMb(),
            'addonMb' => $subscription ? (int) SubscriptionAddon::query()->forSchool($school)->where('school_subscription_id', $subscription->getKey())->active()
                ->where('type', AddonType::Storage->value)->sum('units') : 0,
            'files' => (int) $byCategory->sum('files'),
            'byCategory' => array_values(array_filter(array_map(fn (StorageCategory $c) => isset($byCategory[$c->value]) ? [
                'category' => $c->value, 'label' => $c->label(), 'files' => (int) $byCategory[$c->value]->files, 'bytes' => (int) $byCategory[$c->value]->bytes,
            ] : null, StorageCategory::cases()))),
        ];
    }

    private function assertRoom(School $school, int $size, ?string $replaces, string $disk, string $field): void
    {
        $quota = $this->quotaBytes($school);

        // Phase 13.1: no storage allowance configured = refuse (fail safe), never unlimited.
        if ($quota === null) {
            throw ValidationException::withMessages([$field => $this->notConfiguredReason($school) ?? self::NOT_CONFIGURED]);
        }

        $freed = $replaces !== null
            ? (int) StoredFile::query()->forSchool($school)->current()->where('disk', $disk)->where('path_hash', hash('sha256', $replaces))->value('size_bytes')
            : 0;

        if ($this->usedBytes($school) - $freed + $size > $quota) {
            throw ValidationException::withMessages([$field => 'The school\'s storage is full: this file does not fit in the storage of its plan. Remove files or add storage (Storage).']);
        }
    }

    private function record(School $school, string $disk, string $path, StorageCategory $category, int $size, ?Model $owner, ?User $actor): void
    {
        try {
            (new StoredFile)->forceFill([
                'school_id' => $school->getKey(),
                'disk' => $disk,
                'path' => $path,
                'path_hash' => hash('sha256', $path),
                'category' => $category->value,
                'size_bytes' => max(0, $size),
                'owner_type' => $owner?->getMorphClass(),
                'owner_id' => $owner?->getKey(),
                'uploaded_by' => $actor?->getKey(),
            ])->save();
        } catch (UniqueConstraintViolationException) {
            // The same file again (for example after a closed record): reopen it with its current size.
            StoredFile::query()->where('disk', $disk)->where('path_hash', hash('sha256', $path))->update([
                'size_bytes' => max(0, $size), 'category' => $category->value, 'deleted_at' => null, 'deleted_by' => null, 'updated_at' => now(),
            ]);
        }
    }

    private function guard(School $school): void
    {
        if ($this->context->hasSchool() && $this->context->id() !== $school->getKey()) {
            throw new TenantViolationException('Cannot read another school\'s storage.');
        }
    }
}

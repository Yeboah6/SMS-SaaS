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
 * - with an active subscription (trial, active, grace): the plan's storage (or the school's negotiated storage) plus
 *   active storage add-ons (EntitlementService);
 * - with a subscription that no longer grants access: the plan's own storage only (add-ons ended with the period);
 *   files are kept and stay available;
 * - no storage set on the plan, or no subscription at all: no limit (usage is still recorded); storage add-ons bought
 *   by such a school stay recorded as entitlements but do not create a limit.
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

    /** Bytes the school may use, or null when no limit applies. */
    public function quotaBytes(School $school): ?int
    {
        $this->guard($school);
        $subscription = SchoolSubscription::query()->forSchool($school)->with('plan')->first();

        $base = $subscription?->storage_quota_override_mb ?? $subscription?->plan?->storage_quota_mb;

        // No plan storage set: no limit. Storage add-ons raise a limit; they never create one (the Phase 6 entitlement
        // figure for such a school is the add-on alone, which must not shrink an unlimited school when it buys storage).
        if ($subscription === null || $base === null) {
            return null;
        }

        $mb = $this->entitlements->grantsAccess($subscription)
            ? ($this->entitlements->fromSubscription($subscription)->storageQuotaMb() ?? $base)
            : $base;

        return $mb * 1024 * 1024;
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
        $subscription = SchoolSubscription::query()->forSchool($school)->first();
        $percent = $quota ? (int) min(100, floor($used * 100 / max(1, $quota))) : null;

        return [
            'quotaBytes' => $quota,
            'usedBytes' => $used,
            'availableBytes' => $quota === null ? null : max(0, $quota - $used),
            'percent' => $percent,
            'state' => $quota === null ? 'unlimited' : ($used >= $quota ? 'full' : ($percent >= (int) config('subscriptions.storage.warning_percent', 90) ? 'warning' : 'ok')),
            'subscriptionActive' => $subscription !== null && $this->entitlements->grantsAccess($subscription),
            'baseMb' => $subscription ? ($subscription->storage_quota_override_mb ?? $subscription->plan()->value('storage_quota_mb')) : null,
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

        if ($quota === null) {
            return;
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

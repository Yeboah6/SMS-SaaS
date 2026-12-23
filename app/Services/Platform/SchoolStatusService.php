<?php

namespace App\Services\Platform;

use App\Enums\NotificationCategory;
use App\Enums\SchoolStatus;
use App\Models\Platform\School;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Changes a school's account status. Subscription state is a separate concept and is not touched here.
 * No school data is deleted: a suspended school simply stops resolving as a tenant (see TenantResolver).
 */
class SchoolStatusService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly PlatformNotifier $notifier,
        private readonly AuditLogger $audit,
    ) {}

    public function activate(User $actor, School $school): School
    {
        Gate::forUser($actor)->authorize('activate', $school);

        return $this->change($actor, $school, [SchoolStatus::Onboarding], SchoolStatus::Active, 'platform.school.activated', null);
    }

    public function suspend(User $actor, School $school, string $reason): School
    {
        Gate::forUser($actor)->authorize('suspend', $school);

        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A reason is required to suspend a school.']);
        }

        return $this->change($actor, $school, [SchoolStatus::Active, SchoolStatus::Onboarding], SchoolStatus::Suspended, 'platform.school.suspended', $reason);
    }

    /** Returns a suspended school to `active`, or to `onboarding` if it was never activated. */
    public function reactivate(User $actor, School $school, ?string $reason = null): School
    {
        Gate::forUser($actor)->authorize('reactivate', $school);

        return $this->change($actor, $school, [SchoolStatus::Suspended], null, 'platform.school.reactivated', $reason);
    }

    /**
     * @param  array<int, SchoolStatus>  $from
     */
    private function change(User $actor, School $school, array $from, ?SchoolStatus $to, string $action, ?string $reason): School
    {
        $this->context->runAsPlatform(function () use ($actor, $school, $from, $to, $action, $reason): void {
            DB::transaction(function () use ($actor, $school, $from, $to, $action, $reason): void {
                $locked = School::query()->whereKey($school->getKey())->lockForUpdate()->firstOrFail();
                $previous = $locked->status;

                if (! in_array($previous, $from, true)) {
                    throw ValidationException::withMessages(['status' => "A {$previous->value} school cannot be changed this way."]);
                }

                $to ??= $locked->activated_at !== null ? SchoolStatus::Active : SchoolStatus::Onboarding;

                $locked->forceFill(['status' => $to])->forceFill(match ($to) {
                    SchoolStatus::Active => ['activated_at' => $locked->activated_at ?? now(), 'suspended_at' => null],
                    SchoolStatus::Suspended => ['suspended_at' => now()],
                    default => ['suspended_at' => null],
                })->save();

                $school->setRawAttributes($locked->getAttributes(), true);

                $this->audit->record($action, $locked, [
                    'previous_status' => $previous->value,
                    'new_status' => $to->value,
                    'reason' => $reason,
                    'changed_at' => now()->toIso8601String(),
                ], $locked, $actor);
            });
        });

        if ($action !== 'platform.school.activated') {
            $this->notifier->notify(
                NotificationCategory::SchoolStatus,
                $school->status === SchoolStatus::Suspended ? 'School suspended' : 'School reactivated',
                "{$school->name} is now {$school->status->value}.",
                '/platform/schools/'.$school->public_id,
            );
        }

        return $school;
    }
}

<?php

namespace App\Services\Subscriptions;

use App\Contracts\Subscriptions\ActiveEnrolmentCounter;
use App\Enums\Subscriptions\AddonType;
use App\Enums\Subscriptions\SubscriptionEventType;
use App\Exceptions\Subscriptions\CapacityExceededException;
use App\Models\Platform\School;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionAddon;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Services\Tenancy\SchoolContext;

/**
 * Student capacity: permitted = plan base capacity (or the negotiated Enterprise capacity) + purchased blocks of 50.
 * Only ACTIVE students count, through the ActiveEnrolmentCounter (Phase 9: ActiveStudentCounter). Staff accounts are
 * never counted: every plan includes unlimited staff. Enrolment (EnrolmentService) checks capacity under a school lock.
 */
class CapacityService
{
    public function __construct(
        private readonly ActiveEnrolmentCounter $counter,
        private readonly EntitlementService $entitlements,
        private readonly SchoolContext $context,
        private readonly SubscriptionHistory $history,
        private readonly SubscriptionNotifier $notifier,
    ) {}

    public static function blockSize(): int
    {
        return (int) config('subscriptions.capacity.block_size');
    }

    /** Extra places bought: blocks x 50. */
    public function additionalPlaces(int $blocks): int
    {
        return $blocks * self::blockSize();
    }

    /**
     * @return array{base: int|null, additional: int, permitted: int|null, active: int|null, countAvailable: bool, remaining: int|null, percent: int|null}
     */
    public function summary(School $school): array
    {
        $entitlements = $this->entitlements->for($school);
        $permitted = $entitlements->studentCapacity();
        $active = $this->activeCount($school);

        return [
            'base' => $entitlements->baseStudentCapacity,
            'additional' => $entitlements->additionalStudentPlaces,
            'permitted' => $permitted,
            'active' => $active,
            'countAvailable' => $this->counter->isAvailable(),
            'remaining' => $permitted !== null && $active !== null ? max(0, $permitted - $active) : null,
            'percent' => $permitted && $active !== null ? (int) floor($active * 100 / $permitted) : null,
        ];
    }

    /** Active students, or null when no counter is available. */
    public function activeCount(School $school): ?int
    {
        return $this->counter->isAvailable() ? $this->counter->activeCount($school) : null;
    }

    /** May $count more students be enrolled? Enrolment modules must call this (or assertCanEnrol) before activating an enrolment. */
    public function canEnrol(School $school, int $count = 1): bool
    {
        $permitted = $this->entitlements->for($school)->studentCapacity();

        if ($permitted === null) {
            return false;
        }

        return ($this->activeCount($school) ?? 0) + $count <= $permitted;
    }

    public function assertCanEnrol(School $school, int $count = 1): void
    {
        if (! $this->canEnrol($school, $count)) {
            throw new CapacityExceededException($this->entitlements->for($school)->studentCapacity(), $this->activeCount($school), $count);
        }
    }

    /** Capacity a subscription would have on $plan, keeping its purchased blocks. Null when a custom capacity is not set. */
    public function permittedOn(SchoolSubscription $subscription, SubscriptionPlan $plan, ?int $customCapacity = null, int $removedPlaces = 0): ?int
    {
        $base = $plan->has_custom_capacity ? ($customCapacity ?? ($plan->getKey() === $subscription->subscription_plan_id ? $subscription->student_capacity_override : null)) : $plan->base_student_capacity;

        if ($base === null) {
            return null;
        }

        $additional = (int) SubscriptionAddon::query()->forSchool($subscription->school_id)->where('school_subscription_id', $subscription->getKey())
            ->active()->ofType(AddonType::StudentCapacity)->sum('units');

        return $base + max(0, $additional - $removedPlaces);
    }

    /** Whether the school's active students fit in $permitted. Unknown counts (no enrolment module) fit. */
    public function fits(School $school, ?int $permitted): bool
    {
        if ($permitted === null) {
            return false;
        }

        $active = $this->activeCount($school);

        return $active === null || $active <= $permitted;
    }

    /**
     * Sends "approaching limit" / "reached" notices once per capacity level. The enrolment module calls this after
     * enrolments change; the scheduler also calls it.
     */
    public function checkThresholds(School $school): ?string
    {
        $subscription = SchoolSubscription::query()->forSchool($school)->first();
        $summary = $this->summary($school);

        if ($subscription === null || $summary['permitted'] === null || $summary['active'] === null) {
            return null;
        }

        $level = match (true) {
            $summary['active'] >= $summary['permitted'] => SubscriptionEventType::CapacityReached,
            $summary['percent'] >= (int) config('subscriptions.capacity.warning_percent') => SubscriptionEventType::CapacityWarning,
            default => null,
        };

        if ($level === null) {
            return null;
        }

        $key = "{$level->value}:{$subscription->getKey()}:{$summary['permitted']}";
        $recorded = $this->context->runAs($school, fn () => $this->history->record($subscription, $level, $summary, idempotencyKey: $key));

        if ($recorded) {
            $reached = $level === SubscriptionEventType::CapacityReached;
            $this->notifier->send(
                $subscription,
                $level->value,
                $reached ? 'Student capacity reached' : 'Student capacity approaching limit',
                "{$summary['active']} of {$summary['permitted']} permitted active students are enrolled.",
            );
        }

        return $level->value;
    }
}

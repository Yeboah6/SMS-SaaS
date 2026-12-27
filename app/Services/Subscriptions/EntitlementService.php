<?php

namespace App\Services\Subscriptions;

use App\Enums\Subscriptions\AddonType;
use App\Enums\Subscriptions\Feature;
use App\Enums\Subscriptions\SubscriptionStatus;
use App\Exceptions\Subscriptions\FeatureNotEntitledException;
use App\Exceptions\Tenancy\TenantViolationException;
use App\Models\Platform\School;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionAddon;
use App\Services\Tenancy\SchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * The entitlement engine. Answers "may this school do X?" from server-side data only. Inside a school request it only
 * ever resolves the current school; the platform may resolve any school.
 *
 * Time limits are enforced here as well as by the scheduler: an expired trial or grace period grants nothing even
 * if the scheduled job has not run yet.
 */
class EntitlementService
{
    public function __construct(private readonly SchoolContext $context) {}

    /** Entitlements of the school in the current request. */
    public function current(): SchoolEntitlements
    {
        return $this->for($this->context->schoolOrFail());
    }

    public function for(School $school): SchoolEntitlements
    {
        $this->guard($school);

        $subscription = SchoolSubscription::query()->forSchool($school)->with('plan.features')->first();

        return $subscription ? $this->fromSubscription($subscription) : SchoolEntitlements::none();
    }

    public function fromSubscription(SchoolSubscription $subscription): SchoolEntitlements
    {
        $subscription->loadMissing('plan.features');
        $addons = SubscriptionAddon::query()->forSchool($subscription->school_id)
            ->where('school_subscription_id', $subscription->getKey())->active()
            ->whereIn('type', [AddonType::StudentCapacity->value, AddonType::Storage->value])
            ->selectRaw('type, sum(units) as total')->groupBy('type')->pluck('total', 'type');

        return $this->build($subscription, $addons->all());
    }

    /**
     * Phase 14, platform only: entitlements of many subscriptions (platform analytics) with one add-on query instead
     * of one per school. Same rules as fromSubscription().
     *
     * @param  Collection<int, SchoolSubscription>  $subscriptions
     * @return array<int, SchoolEntitlements> keyed by subscription id
     */
    public function fromSubscriptions(Collection $subscriptions): array
    {
        if (! $this->context->isPlatform()) {
            throw new TenantViolationException('Only the platform can read several schools\' entitlements.');
        }

        $subscriptions->loadMissing('plan.features');
        $sums = SubscriptionAddon::query()->whereIn('school_subscription_id', $subscriptions->modelKeys() ?: [0])->active()
            ->whereIn('type', [AddonType::StudentCapacity->value, AddonType::Storage->value])
            ->selectRaw('school_subscription_id, type, sum(units) as total')->groupBy('school_subscription_id', 'type')->get()
            ->groupBy('school_subscription_id');

        return $subscriptions->mapWithKeys(fn (SchoolSubscription $s) => [
            $s->getKey() => $this->build($s, ($sums[$s->getKey()] ?? collect())->pluck('total', 'type')->all()),
        ])->all();
    }

    /**
     * @param  array<string, int|string>  $addons  units of active recurring add-ons by type
     */
    private function build(SchoolSubscription $subscription, array $addons): SchoolEntitlements
    {
        $plan = $subscription->plan;

        return new SchoolEntitlements(
            status: $subscription->status,
            planCode: $plan->code,
            planName: $plan->name,
            features: $plan->features->pluck('feature_key')->sort()->values()->all(),
            grantsAccess: $this->grantsAccess($subscription),
            baseStudentCapacity: $plan->has_custom_capacity ? $subscription->student_capacity_override : ($subscription->student_capacity_override ?? $plan->base_student_capacity),
            additionalStudentPlaces: (int) ($addons[AddonType::StudentCapacity->value] ?? 0),
            smsAllowancePerTerm: $subscription->sms_allowance_override ?? $plan->sms_allowance_per_term,
            baseStorageQuotaMb: $subscription->storage_quota_override_mb ?? $plan->storage_quota_mb,
            additionalStorageMb: (int) ($addons[AddonType::Storage->value] ?? 0),
            trialEndsAt: $subscription->trial_ends_at ? CarbonImmutable::instance($subscription->trial_ends_at) : null,
            graceEndsAt: $subscription->grace_ends_at ? CarbonImmutable::instance($subscription->grace_ends_at) : null,
            currentPeriodEnd: $subscription->current_period_end ? CarbonImmutable::instance($subscription->current_period_end) : null,
        );
    }

    /** Status plus time limits. Grace policy: past due and grace period keep full access until grace_ends_at. */
    public function grantsAccess(SchoolSubscription $subscription): bool
    {
        $now = now();

        return match ($subscription->status) {
            SubscriptionStatus::Trial => $subscription->trial_ends_at !== null && $subscription->trial_ends_at->isAfter($now),
            SubscriptionStatus::Active => $subscription->current_period_end === null
                || $subscription->current_period_end->isAfter($now)
                || $subscription->current_period_end->addDays((int) config('subscriptions.grace.days'))->isAfter($now),
            SubscriptionStatus::PastDue, SubscriptionStatus::GracePeriod => $subscription->grace_ends_at === null || $subscription->grace_ends_at->isAfter($now),
            default => false,
        };
    }

    public function hasFeature(School $school, Feature|string $feature): bool
    {
        return $this->for($school)->hasFeature($feature);
    }

    /** Throws unless the school's subscription currently grants access (and the feature, when given). */
    public function authorize(School $school, Feature|string|null $feature = null): SchoolEntitlements
    {
        $entitlements = $this->for($school);

        if (! $entitlements->grantsAccess) {
            throw new FeatureNotEntitledException;
        }

        if ($feature !== null && ! $entitlements->hasFeature($feature)) {
            throw new FeatureNotEntitledException($feature instanceof Feature ? $feature->value : $feature);
        }

        return $entitlements;
    }

    private function guard(School $school): void
    {
        if ($this->context->hasSchool() && $this->context->id() !== $school->getKey()) {
            throw new TenantViolationException('Cannot read another school\'s entitlements.');
        }
    }
}

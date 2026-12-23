<?php

namespace App\Services\Subscriptions;

use App\Enums\Subscriptions\BillingFrequency;
use App\Enums\Subscriptions\Feature;
use App\Models\Subscriptions\Addon;
use App\Models\Subscriptions\Price;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Plan catalogue administration. Plans already used by a subscription are protected from destructive changes:
 * their code cannot change, features cannot be removed and capacity, SMS or storage cannot be reduced (create a new
 * plan instead). Price changes create a new price row; existing periods keep the price they were sold at.
 */
class PlanCatalogueService
{
    public function __construct(
        private readonly PricingCalculator $calculator,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data): SubscriptionPlan
    {
        Gate::forUser($actor)->authorize('manage', SubscriptionPlan::class);

        $plan = DB::transaction(function () use ($data): SubscriptionPlan {
            $plan = SubscriptionPlan::create([
                'code' => $data['code'],
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'sort_order' => $data['sort_order'] ?? ((int) SubscriptionPlan::query()->max('sort_order') + 1),
                'base_student_capacity' => ($data['has_custom_capacity'] ?? false) ? null : $data['base_student_capacity'],
                'has_custom_capacity' => (bool) ($data['has_custom_capacity'] ?? false),
                'sms_allowance_per_term' => $data['sms_allowance_per_term'] ?? null,
                'storage_quota_mb' => $data['storage_quota_mb'] ?? null,
                'is_active' => false,
            ]);

            foreach ($this->coreFeatures() as $feature) {
                $plan->features()->create(['feature_key' => $feature]);
            }

            return $plan;
        });

        $this->audit->record('platform.plan.created', $plan, ['code' => $plan->code], null, $actor);

        return $plan;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, SubscriptionPlan $plan, array $data): SubscriptionPlan
    {
        Gate::forUser($actor)->authorize('manage', $plan);

        DB::transaction(function () use ($plan, $data): void {
            $plan = SubscriptionPlan::query()->whereKey($plan->getKey())->lockForUpdate()->firstOrFail();
            $inUse = $plan->isInUse();

            if ($inUse) {
                foreach (['base_student_capacity', 'sms_allowance_per_term', 'storage_quota_mb'] as $field) {
                    if (array_key_exists($field, $data) && $plan->{$field} !== null && ($data[$field] === null || (int) $data[$field] < $plan->{$field})) {
                        throw ValidationException::withMessages([$field => 'This plan is used by subscriptions: it cannot be reduced. Create a new plan instead.']);
                    }
                }
            }

            if (! $plan->has_custom_capacity && array_key_exists('base_student_capacity', $data) && $data['base_student_capacity'] === null) {
                throw ValidationException::withMessages(['base_student_capacity' => 'Set a student capacity.']);
            }

            $plan->fill(array_intersect_key($data, array_flip(['name', 'description', 'sort_order', 'base_student_capacity', 'sms_allowance_per_term', 'storage_quota_mb'])));

            if ($plan->has_custom_capacity) {
                $plan->base_student_capacity = null;
            }

            $this->changed = $plan->getDirty();
            $plan->save();
        });

        if ($this->changed !== []) {
            $this->audit->record('platform.plan.updated', $plan, ['changes' => $this->changed], null, $actor);
        }

        return $plan->refresh();
    }

    /** @var array<string, mixed> */
    private array $changed = [];

    /**
     * @param  array<int, string>  $features
     */
    public function setFeatures(User $actor, SubscriptionPlan $plan, array $features): void
    {
        Gate::forUser($actor)->authorize('manage', $plan);

        $features = array_values(array_unique(array_intersect($features, Feature::values())));
        $features = array_values(array_unique([...$this->coreFeatures(), ...$features]));

        [$added, $removed] = DB::transaction(function () use ($plan, $features): array {
            SubscriptionPlan::query()->whereKey($plan->getKey())->lockForUpdate()->firstOrFail();
            $current = $plan->features()->pluck('feature_key')->all();
            $added = array_values(array_diff($features, $current));
            $removed = array_values(array_diff($current, $features));

            if ($removed !== [] && $plan->isInUse()) {
                throw ValidationException::withMessages(['features' => 'This plan is used by subscriptions: features cannot be removed. Create a new plan instead.']);
            }

            $plan->features()->whereIn('feature_key', $removed)->delete();

            foreach ($added as $feature) {
                $plan->features()->create(['feature_key' => $feature]);
            }

            return [$added, $removed];
        });

        if ($added !== [] || $removed !== []) {
            $this->audit->record('platform.plan.features_updated', $plan, ['added' => $added, 'removed' => $removed], null, $actor);
        }
    }

    /**
     * Sets (or clears, with null) the monthly and termly prices. The annual price is always derived from the monthly
     * price with the annual discount, so it cannot be set directly.
     *
     * @param  array{monthly?: string|null, termly?: string|null}  $amounts
     */
    public function setPrices(User $actor, SubscriptionPlan $plan, array $amounts): void
    {
        Gate::forUser($actor)->authorize('manage', $plan);
        $currency = (string) config('subscriptions.currency');
        $changes = [];

        DB::transaction(function () use ($actor, $plan, $amounts, $currency, &$changes): void {
            SubscriptionPlan::query()->whereKey($plan->getKey())->lockForUpdate()->firstOrFail();

            foreach ([BillingFrequency::Monthly, BillingFrequency::Termly] as $frequency) {
                if (! array_key_exists($frequency->value, $amounts)) {
                    continue;
                }

                $money = $amounts[$frequency->value] === null || $amounts[$frequency->value] === '' ? null : Money::of((string) $amounts[$frequency->value], $currency);

                if ($this->replace($actor, ['subscription_plan_id' => $plan->getKey()], $frequency->value, $money, false)) {
                    $changes[$frequency->value] = $money?->amount();
                }

                if ($frequency === BillingFrequency::Monthly) {
                    $annual = $money ? $this->calculator->annualFromMonthly($money) : null;

                    if ($this->replace($actor, ['subscription_plan_id' => $plan->getKey()], BillingFrequency::Annual->value, $annual, true)) {
                        $changes['annual'] = $annual?->amount();
                    }
                }
            }
        });

        if ($changes !== []) {
            $this->audit->record('platform.price.plan_updated', $plan, ['plan' => $plan->code, 'currency' => $currency, 'prices' => $changes], null, $actor);
        }
    }

    /**
     * @param  array<int, int>  $addonIds
     */
    public function setAddons(User $actor, SubscriptionPlan $plan, array $addonIds): void
    {
        Gate::forUser($actor)->authorize('manage', $plan);
        $ids = Addon::query()->whereIn('id', $addonIds)->pluck('id')->all();
        $result = $plan->addons()->sync($ids);

        if ($result['attached'] !== [] || $result['detached'] !== []) {
            $this->audit->record('platform.plan.addons_updated', $plan, ['attached' => $result['attached'], 'detached' => $result['detached']], null, $actor);
        }
    }

    public function setActive(User $actor, SubscriptionPlan $plan, bool $active): void
    {
        Gate::forUser($actor)->authorize('manage', $plan);

        if ($plan->is_active === $active) {
            return;
        }

        $plan->forceFill(['is_active' => $active])->save();
        $this->audit->record($active ? 'platform.plan.activated' : 'platform.plan.deactivated', $plan, ['code' => $plan->code], null, $actor);
    }

    /**
     * Supersedes the current price (if any) and adds the new one. Returns false when nothing changed.
     *
     * @param  array<string, int>  $owner
     */
    public function replace(User $actor, array $owner, string $frequency, ?Money $money, bool $derived): bool
    {
        if ($money !== null && ! $money->isPositive()) {
            throw ValidationException::withMessages([$frequency => 'Prices must be greater than zero.']);
        }

        $current = Price::query()->where($owner)->where('billing_frequency', $frequency)->where('currency', $money?->currency ?? (string) config('subscriptions.currency'))
            ->whereNull('superseded_at')->lockForUpdate()->first();

        if ($current !== null && $money !== null && $current->money()->equals($money)) {
            return false;
        }

        if ($current === null && $money === null) {
            return false;
        }

        $current?->forceFill(['superseded_at' => now()])->save();

        if ($money !== null) {
            (new Price)->forceFill($owner + [
                'billing_frequency' => $frequency,
                'currency' => $money->currency,
                'amount' => $money->amount(),
                'is_derived' => $derived,
                'effective_from' => now(),
                'created_by' => $actor->getKey(),
            ])->save();
        }

        return true;
    }

    /**
     * @return array<int, string>
     */
    private function coreFeatures(): array
    {
        return array_map(fn (Feature $f) => $f->value, array_filter(Feature::cases(), fn (Feature $f) => $f->isCore()));
    }
}

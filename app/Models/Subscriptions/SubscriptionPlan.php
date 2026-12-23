<?php

namespace App\Models\Subscriptions;

use App\Enums\Subscriptions\BillingFrequency;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A plan in the platform catalogue. Not school-owned. Changes go through PlanCatalogueService. */
#[Fillable(['code', 'name', 'description', 'sort_order', 'base_student_capacity', 'has_custom_capacity', 'sms_allowance_per_term', 'storage_quota_mb', 'is_active'])]
class SubscriptionPlan extends Model
{
    use HasUlids;

    /**
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'base_student_capacity' => 'integer',
            'has_custom_capacity' => 'boolean',
            'sms_allowance_per_term' => 'integer',
            'storage_quota_mb' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function features(): HasMany
    {
        return $this->hasMany(PlanFeature::class);
    }

    public function prices(): HasMany
    {
        return $this->hasMany(Price::class);
    }

    public function currentPrices(): HasMany
    {
        return $this->hasMany(Price::class)->whereNull('superseded_at');
    }

    public function addons(): BelongsToMany
    {
        return $this->belongsToMany(Addon::class, 'plan_addons')->withTimestamps();
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(SchoolSubscription::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    public function currentPrice(BillingFrequency $frequency, ?string $currency = null): ?Price
    {
        return $this->currentPrices()
            ->where('billing_frequency', $frequency->value)
            ->where('currency', $currency ?? (string) config('subscriptions.currency'))
            ->first();
    }

    /** True once any school has ever been subscribed to this plan (or changed to or from it). */
    public function isInUse(): bool
    {
        return SchoolSubscription::query()->withoutGlobalScopes()->where('subscription_plan_id', $this->getKey())->exists()
            || SubscriptionPeriod::query()->withoutGlobalScopes()->where('subscription_plan_id', $this->getKey())->exists()
            || SubscriptionChange::query()->withoutGlobalScopes()->where(fn ($q) => $q->where('to_plan_id', $this->getKey())->orWhere('from_plan_id', $this->getKey()))->exists();
    }

    /**
     * Plain description of the plan's entitlements, stored with subscriptions and periods for history.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return [
            'id' => $this->getKey(),
            'code' => $this->code,
            'name' => $this->name,
            'base_student_capacity' => $this->base_student_capacity,
            'has_custom_capacity' => $this->has_custom_capacity,
            'sms_allowance_per_term' => $this->sms_allowance_per_term,
            'storage_quota_mb' => $this->storage_quota_mb,
            'features' => $this->features()->orderBy('feature_key')->pluck('feature_key')->all(),
            'captured_at' => now()->toIso8601String(),
        ];
    }
}

<?php

namespace App\Models\Subscriptions;

use App\Enums\Subscriptions\AddonType;
use App\Enums\Subscriptions\BillingFrequency;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An add-on in the platform catalogue. Not school-owned. Changes go through AddonCatalogueService. */
#[Fillable(['code', 'name', 'description', 'type', 'unit_quantity', 'max_per_purchase', 'sort_order', 'is_active'])]
class Addon extends Model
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
            'type' => AddonType::class,
            'unit_quantity' => 'integer',
            'max_per_purchase' => 'integer',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function prices(): HasMany
    {
        return $this->hasMany(Price::class);
    }

    public function currentPrices(): HasMany
    {
        return $this->hasMany(Price::class)->whereNull('superseded_at');
    }

    public function plans(): BelongsToMany
    {
        return $this->belongsToMany(SubscriptionPlan::class, 'plan_addons')->withTimestamps();
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** Recurring add-ons are priced per billing frequency; one-time add-ons have a single one_time price. */
    public function priceKey(?BillingFrequency $frequency): string
    {
        return $this->type->isRecurring() ? ($frequency?->value ?? BillingFrequency::Monthly->value) : 'one_time';
    }

    public function currentPrice(?BillingFrequency $frequency, ?string $currency = null): ?Price
    {
        return $this->currentPrices()
            ->where('billing_frequency', $this->priceKey($frequency))
            ->where('currency', $currency ?? (string) config('subscriptions.currency'))
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return [
            'id' => $this->getKey(),
            'code' => $this->code,
            'name' => $this->name,
            'type' => $this->type->value,
            'unit_quantity' => $this->unit_quantity,
            'recurring' => $this->type->isRecurring(),
        ];
    }
}

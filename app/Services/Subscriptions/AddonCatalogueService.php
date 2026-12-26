<?php

namespace App\Services\Subscriptions;

use App\Enums\Subscriptions\AddonType;
use App\Enums\Subscriptions\BillingFrequency;
use App\Models\Subscriptions\Addon;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Add-on catalogue administration. Additional student capacity is always sold in blocks of 50; the type of an add-on
 * cannot change once created. Prices: per billing frequency for recurring add-ons, one_time for the others.
 */
class AddonCatalogueService
{
    public function __construct(
        private readonly PlanCatalogueService $plans,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data): Addon
    {
        Gate::forUser($actor)->authorize('manage', Addon::class);
        $type = AddonType::from($data['type']);

        $addon = Addon::create([
            'code' => $data['code'],
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'type' => $type,
            'unit_quantity' => $this->unitQuantity($type, $data['unit_quantity'] ?? null),
            'max_per_purchase' => $data['max_per_purchase'] ?? null,
            'sort_order' => $data['sort_order'] ?? 0,
            'is_active' => false,
        ]);

        $this->audit->record('platform.addon.created', $addon, ['code' => $addon->code, 'type' => $type->value], null, $actor);

        return $addon;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, Addon $addon, array $data): Addon
    {
        Gate::forUser($actor)->authorize('manage', $addon);

        $addon->fill(array_intersect_key($data, array_flip(['name', 'description', 'sort_order', 'max_per_purchase'])));

        if (array_key_exists('unit_quantity', $data)) {
            $addon->unit_quantity = $this->unitQuantity($addon->type, $data['unit_quantity']);
        }

        $changes = $addon->getDirty();
        $addon->save();

        if ($changes !== []) {
            $this->audit->record('platform.addon.updated', $addon, ['changes' => $changes], null, $actor);
        }

        return $addon;
    }

    /**
     * @param  array<string, string|null>  $amounts  keyed by monthly/termly/annual (recurring) or one_time
     */
    public function setPrices(User $actor, Addon $addon, array $amounts): void
    {
        Gate::forUser($actor)->authorize('manage', $addon);
        $currency = (string) config('subscriptions.currency');
        $keys = $addon->type->isRecurring() ? BillingFrequency::values() : ['one_time'];
        $changes = [];

        DB::transaction(function () use ($actor, $addon, $amounts, $keys, $currency, &$changes): void {
            Addon::query()->whereKey($addon->getKey())->lockForUpdate()->firstOrFail();

            foreach ($keys as $key) {
                if (! array_key_exists($key, $amounts)) {
                    continue;
                }

                $money = $amounts[$key] === null || $amounts[$key] === '' ? null : Money::of((string) $amounts[$key], $currency);

                if ($this->plans->replace($actor, ['addon_id' => $addon->getKey()], $key, $money, false)) {
                    $changes[$key] = $money?->amount();
                }
            }
        });

        if ($changes !== []) {
            $this->audit->record('platform.price.addon_updated', $addon, ['addon' => $addon->code, 'currency' => $currency, 'prices' => $changes], null, $actor);
        }
    }

    public function setActive(User $actor, Addon $addon, bool $active): void
    {
        Gate::forUser($actor)->authorize('manage', $addon);

        if ($active && $addon->type->hasUnits() && ! $addon->unit_quantity) {
            throw ValidationException::withMessages(['unit_quantity' => 'Set the quantity per unit before activating this add-on.']);
        }

        if ($addon->is_active === $active) {
            return;
        }

        $addon->forceFill(['is_active' => $active])->save();
        $this->audit->record($active ? 'platform.addon.activated' : 'platform.addon.deactivated', $addon, ['code' => $addon->code], null, $actor);
    }

    private function unitQuantity(AddonType $type, mixed $value): ?int
    {
        return match (true) {
            $type === AddonType::StudentCapacity => CapacityService::blockSize(),
            $type->isService() => null,
            default => $value === null || $value === '' ? null : max(1, (int) $value),
        };
    }
}

<?php

namespace Database\Seeders;

use App\Enums\Subscriptions\AddonType;
use App\Enums\Subscriptions\Feature;
use App\Models\Subscriptions\Addon;
use App\Models\Subscriptions\SubscriptionPlan;
use Illuminate\Database\Seeder;

/**
 * The approved plan catalogue (Phase 6): four plans, their student capacities and feature allocation, and the
 * additional-capacity add-on. NO PRICES are created: they stay unset until the costing exercise is complete and are
 * then entered by a platform administrator. SMS allowances and storage quotas are also left unset for the same reason.
 * Phase 13.1: unset storage is never unlimited: schools on a plan without storage cannot upload files until a platform
 * administrator sets it (SchoolStorageUsage).
 *
 * Idempotent and non-destructive: existing plans and add-ons are never modified.
 */
class SubscriptionCatalogueSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            ['code' => 'starter', 'name' => 'Starter', 'sort_order' => 1, 'capacity' => 200, 'custom' => false,
                'description' => 'Core school management modules and standard school-facing portals for up to 200 active students. Unlimited staff accounts.'],
            ['code' => 'standard', 'name' => 'Standard', 'sort_order' => 2, 'capacity' => 500, 'custom' => false,
                'description' => 'Everything in Starter, plus advanced analytics, enhanced grading, audit capabilities and import/export, for up to 500 active students.'],
            ['code' => 'professional', 'name' => 'Professional', 'sort_order' => 3, 'capacity' => 1000, 'custom' => false,
                'description' => 'Everything in Standard, plus custom reports, advanced audit, automation, configurable API access and priority support, for up to 1,000 active students.'],
            ['code' => 'enterprise', 'name' => 'Enterprise', 'sort_order' => 4, 'capacity' => null, 'custom' => true,
                'description' => 'All Professional functionality with custom capacity, multi-campus support, custom integrations, custom storage and SMS arrangements, dedicated onboarding and support, and service-level agreements.'],
        ];

        $capacity = Addon::query()->firstOrCreate(['code' => 'student-capacity-50'], [
            'name' => 'Additional student capacity (50 students)',
            'description' => 'Adds 50 active student places to the subscription. Billed with every renewal.',
            'type' => AddonType::StudentCapacity,
            'unit_quantity' => (int) config('subscriptions.capacity.block_size'),
            'sort_order' => 1,
            'is_active' => true,
        ]);

        foreach ($plans as $definition) {
            $plan = SubscriptionPlan::query()->firstOrCreate(['code' => $definition['code']], [
                'name' => $definition['name'],
                'description' => $definition['description'],
                'sort_order' => $definition['sort_order'],
                'base_student_capacity' => $definition['capacity'],
                'has_custom_capacity' => $definition['custom'],
                'is_active' => true,
            ]);

            if ($plan->wasRecentlyCreated) {
                foreach (Feature::defaultsFor($plan->code) as $feature) {
                    $plan->features()->create(['feature_key' => $feature->value]);
                }

                $plan->addons()->syncWithoutDetaching([$capacity->getKey()]);
            }
        }
    }
}

<?php

namespace App\Services\Subscriptions;

use App\Enums\Subscriptions\Feature;
use App\Enums\Subscriptions\SubscriptionStatus;
use Carbon\CarbonImmutable;

/**
 * What a school is entitled to right now, resolved on the server from its subscription, plan and add-ons.
 * Immutable; build it with EntitlementService.
 */
final class SchoolEntitlements
{
    /**
     * @param  array<int, string>  $features
     */
    public function __construct(
        public readonly ?SubscriptionStatus $status,
        public readonly ?string $planCode,
        public readonly ?string $planName,
        public readonly array $features,
        public readonly bool $grantsAccess,
        public readonly ?int $baseStudentCapacity,
        public readonly int $additionalStudentPlaces,
        public readonly ?int $smsAllowancePerTerm,
        public readonly ?int $baseStorageQuotaMb,
        public readonly int $additionalStorageMb,
        public readonly ?CarbonImmutable $trialEndsAt,
        public readonly ?CarbonImmutable $graceEndsAt,
        public readonly ?CarbonImmutable $currentPeriodEnd,
    ) {}

    public static function none(): self
    {
        return new self(null, null, null, [], false, null, 0, null, null, 0, null, null, null);
    }

    public function hasSubscription(): bool
    {
        return $this->status !== null;
    }

    /** Whether the plan grants the feature AND the subscription currently grants access. */
    public function hasFeature(Feature|string $feature): bool
    {
        return $this->grantsAccess && in_array($feature instanceof Feature ? $feature->value : $feature, $this->features, true);
    }

    /** Permitted active students (base + purchased blocks), or null when no capacity applies (no access, or a custom capacity not yet set). */
    public function studentCapacity(): ?int
    {
        if (! $this->grantsAccess || $this->baseStudentCapacity === null) {
            return null;
        }

        return $this->baseStudentCapacity + $this->additionalStudentPlaces;
    }

    /**
     * Total storage quota in MB (base + storage add-ons), or null when not configured. Phase 13.1: storage add-ons add
     * to a configured base; on their own they no longer make a quota (before, an unconfigured plan plus an add-on
     * counted as the add-on alone). Not configured is never unlimited (SchoolStorageUsage refuses uploads).
     */
    public function storageQuotaMb(): ?int
    {
        if (! $this->grantsAccess || $this->baseStorageQuotaMb === null) {
            return null;
        }

        return $this->baseStorageQuotaMb + $this->additionalStorageMb;
    }

    public function isTrial(): bool
    {
        return $this->status === SubscriptionStatus::Trial && $this->grantsAccess;
    }

    public function isInGrace(): bool
    {
        return in_array($this->status, [SubscriptionStatus::PastDue, SubscriptionStatus::GracePeriod], true) && $this->grantsAccess;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status?->value,
            'plan' => $this->planCode ? ['code' => $this->planCode, 'name' => $this->planName] : null,
            'grantsAccess' => $this->grantsAccess,
            'isTrial' => $this->isTrial(),
            'isInGrace' => $this->isInGrace(),
            'features' => array_map(fn (string $key): array => ['key' => $key, 'label' => Feature::tryFrom($key)?->label() ?? $key], $this->features),
            'studentCapacity' => $this->studentCapacity(),
            'baseStudentCapacity' => $this->baseStudentCapacity,
            'additionalStudentPlaces' => $this->additionalStudentPlaces,
            'smsAllowancePerTerm' => $this->smsAllowancePerTerm,
            'storageQuotaMb' => $this->storageQuotaMb(),
            'trialEndsAt' => $this->trialEndsAt?->toIso8601String(),
            'graceEndsAt' => $this->graceEndsAt?->toIso8601String(),
            'currentPeriodEnd' => $this->currentPeriodEnd?->toIso8601String(),
        ];
    }
}

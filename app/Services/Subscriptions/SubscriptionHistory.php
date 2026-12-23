<?php

namespace App\Services\Subscriptions;

use App\Enums\Subscriptions\SubscriptionEventType;
use App\Enums\Subscriptions\SubscriptionStatus;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionEvent;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;

/** Writes the append-only subscription history. An idempotency key makes a write happen at most once. */
class SubscriptionHistory
{
    /**
     * @param  array<string, mixed>  $data
     * @return bool false when an event with the same idempotency key already exists
     */
    public function record(
        SchoolSubscription $subscription,
        SubscriptionEventType $type,
        array $data = [],
        ?User $actor = null,
        ?SubscriptionStatus $from = null,
        ?SubscriptionStatus $to = null,
        ?int $fromPlanId = null,
        ?int $toPlanId = null,
        ?string $idempotencyKey = null,
    ): bool {
        if ($idempotencyKey !== null && $this->seen($idempotencyKey)) {
            return false;
        }

        try {
            (new SubscriptionEvent)->forceFill([
                'school_id' => $subscription->school_id,
                'school_subscription_id' => $subscription->getKey(),
                'type' => $type,
                'from_status' => $from?->value,
                'to_status' => $to?->value,
                'from_plan_id' => $fromPlanId,
                'to_plan_id' => $toPlanId,
                'data' => $data ?: null,
                'actor_id' => $actor?->getKey(),
                'idempotency_key' => $idempotencyKey,
                'occurred_at' => now(),
            ])->save();
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    public function seen(string $idempotencyKey): bool
    {
        return SubscriptionEvent::query()->withoutGlobalScopes()->where('idempotency_key', $idempotencyKey)->exists();
    }
}

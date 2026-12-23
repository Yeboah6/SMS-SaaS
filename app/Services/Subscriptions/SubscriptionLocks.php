<?php

namespace App\Services\Subscriptions;

use App\Exceptions\Tenancy\TenantViolationException;
use App\Models\Platform\School;
use App\Models\Subscriptions\SchoolSubscription;
use App\Services\Tenancy\SchoolContext;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Runs subscription work for one school: refuses another school inside a school request, switches to that school's
 * context, opens a transaction and locks the school's subscription row (and the school row, so two first-time
 * requests cannot both create a subscription).
 */
class SubscriptionLocks
{
    public function __construct(private readonly SchoolContext $context) {}

    /**
     * @template T
     *
     * @param  Closure(SchoolSubscription|null): T  $callback
     * @return T
     */
    public function run(School $school, Closure $callback): mixed
    {
        if ($this->context->hasSchool() && $this->context->id() !== $school->getKey()) {
            throw new TenantViolationException('Cannot change another school\'s subscription.');
        }

        return $this->context->runAs($school, fn () => DB::transaction(function () use ($school, $callback) {
            School::query()->whereKey($school->getKey())->lockForUpdate()->first();

            $subscription = SchoolSubscription::query()->forSchool($school)->lockForUpdate()->first();
            $subscription?->setRelation('school', $school);

            return $callback($subscription);
        }));
    }
}

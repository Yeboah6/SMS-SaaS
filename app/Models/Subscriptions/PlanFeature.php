<?php

namespace App\Models\Subscriptions;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One feature key granted by a plan (see App\Enums\Subscriptions\Feature). */
#[Fillable(['feature_key'])]
class PlanFeature extends Model
{
    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id');
    }
}

<?php

namespace App\Models\Subscriptions;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A configured price. Rows are never edited: a change supersedes the current row and adds a new one, so every
 * subscription and billing action can point at the exact price it used.
 */
class Price extends Model
{
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'is_derived' => 'boolean',
            'effective_from' => 'datetime',
            'superseded_at' => 'datetime',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id');
    }

    public function addon(): BelongsTo
    {
        return $this->belongsTo(Addon::class);
    }

    public function money(): Money
    {
        return Money::of($this->amount, $this->currency);
    }
}

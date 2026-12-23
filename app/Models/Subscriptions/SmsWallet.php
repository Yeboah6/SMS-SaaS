<?php

namespace App\Models\Subscriptions;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Cached SMS balance of a school. Changed only by SmsWalletService, together with a ledger entry. */
class SmsWallet extends Model
{
    use BelongsToSchool;

    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['balance' => 'integer'];
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(SmsWalletTransaction::class);
    }
}

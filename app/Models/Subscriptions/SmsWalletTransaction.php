<?php

namespace App\Models\Subscriptions;

use App\Enums\Subscriptions\SmsTransactionType;
use App\Models\Academic\AcademicTerm;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One immutable SMS ledger entry. */
class SmsWalletTransaction extends Model
{
    use BelongsToSchool;

    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(fn () => false);
        static::deleting(fn () => false);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => SmsTransactionType::class,
            'credits' => 'integer',
            'included_credits' => 'integer',
            'balance_after' => 'integer',
            'expires_at' => 'datetime',
        ];
    }

    public function academicTerm(): BelongsTo
    {
        return $this->belongsTo(AcademicTerm::class);
    }
}

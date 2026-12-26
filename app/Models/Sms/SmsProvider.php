<?php

namespace App\Models\Sms;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Phase 13. A configured SMS gateway (platform-owned). Credentials and the webhook secret are encrypted by the casts
 * below with the application key, hidden from serialisation, and only ever decrypted to build an adapter. Changed only
 * through SmsProviderService (platform.sms.manage, audited).
 */
class SmsProvider extends Model
{
    use HasUlids;

    protected $guarded = ['*'];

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

    protected $hidden = ['credentials', 'webhook_secret'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'webhook_secret' => 'encrypted',
            'is_active' => 'boolean',
            'is_default' => 'boolean',
            'delivery_reports_enabled' => 'boolean',
            'timeout_seconds' => 'integer',
            'max_attempts' => 'integer',
            'retry_backoff_seconds' => 'integer',
        ];
    }

    public function scopeUsable(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}

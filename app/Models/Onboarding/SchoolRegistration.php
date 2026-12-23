<?php

namespace App\Models\Onboarding;

use App\Enums\Onboarding\RegistrationStatus;
use App\Models\Platform\School;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A public school registration waiting for its administrator to confirm the email address. Not school-owned: the
 * school only exists once the registration is confirmed. All columns are set by the registration service (no mass
 * assignment), the payload is encrypted and the token is stored as a hash only.
 */
class SchoolRegistration extends Model
{
    use HasUlids;

    protected $hidden = ['token_hash', 'password_hash', 'payload'];

    /**
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'status' => RegistrationStatus::class,
            'expires_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
